<?php

namespace App\Services;

use App\Models\BankImport;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Smalot\PdfParser\Parser;
use App\Services\BankParsers\ParserRegistry;
use App\Services\BankParsers\RoyalBankOfScotlandParser;

/**
 * Statement verification engine (HD_Bank_Statement_OCR_Verification_Guide).
 *
 * Extracting text from a bank statement does not prove every transaction was
 * captured, so this service checks page coverage, parsed-row validity, running
 * balances, opening/closing balance maths, duplicates and date gaps, records the
 * exceptions, and decides whether the statement may be sent to reconciliation.
 */
class BankStatementVerificationService
{
    public const PENDING = 'pending';
    public const READY = 'ready_for_reconciliation';
    public const REVIEW = 'needs_accountant_review';
    public const FAILED = 'extraction_failed';
    public const VERIFIED = 'verified';

    /** Exceptions this service regenerates on every check (kept out of the audit trail). */
    private const AUTO_CODES = [
        'unparsed_transaction_rows',
        'page_without_rows',
        'balance_mismatch',
        'balance_not_detected',
        'closing_balance_from_last_row',
        'running_balance_mismatch',
        'possible_duplicate',
        'statement_period_gap',
        'no_transactions_extracted',
        'ocr_no_page_mapping',
        'derived_balances_only',
        'duplicate_line_skipped',
    ];

    /** Summary / footer text: the day's transactions are over, forget the carried date. */
    private const CARRY_END = '/^(?:total\s+(?:outgoings?|incomings?|payments?|credits?|debits?|charges?|fees?|paid|received|money|out|in)\b'
        . '|(?:your\s+|account\s+|statement\s+)?summary\b'
        . '|closing\s+balance\b'
        . '|overdraft\b|arranged\s+overdraft|unarranged\s+overdraft|credit\s+limit\b'
        . '|interest\s+rate\b'
        . '|how\s+(?:your|we)\b'
        . '|important\s+information\b|financial\s+services\b|fscs\b'
        . '|payments?\s+(?:in|out)\b|money\s+(?:in|out)\b|paid\s+(?:in|out)\b'
        . ')/iu';

    /** Page furniture inside the table: skip it but keep the carried date (a day can span pages). */
    private const CARRY_SKIP = '/^(?:page\s*\d+|statement\b|sort\s*code|account\s+(?:number|name|no)|iban|bic\b'
        . '|opening\s+balance|balance\s+(?:brought|carried)|continued'
        . '|(?:date|description|details|pmnt|type|amount)$'
        . '|(?:date|description|details|pmnt|type)\b.*\b(?:description|details|amount|balance|paid|money|debits?|credits?)\b'
        . ')/iu';

    private const DATE_LINE = '/^(\d{2}[\/\-]\d{2}[\/\-](?:\d{4}|\d{2})|\d{1,2}\s+[A-Za-z]{3,9}\s+(?:\d{4}|\d{2}))\b\s*(.*)$/u';

    private const DATE_FORMATS = [
        'd/m/Y', 'j/n/Y', 'd-m-Y', 'j-n-Y', 'd M Y', 'j M Y', 'd F Y', 'j F Y',
        'd M y', 'j M y', 'd-m-y', 'j-n-y', 'd/m/y', 'j/m/y',
    ];

    private const DEBIT_INDICATORS = [
        'DEB', 'DD', 'SO', 'FPO', 'PAY', 'CHG', 'FEE', 'DR',
        'DIRECT DEBIT', 'STANDING ORDER', 'APPLE PAY', 'GOOGLE PAY',
        'CONTACTLESS', 'CHIP & PIN', 'CARD PAYMENT', 'ONLINE PAYMENT',
        'CASH DEPOSIT CHARGE', 'SERVICE CHARGE', 'SERVICE CHARGES',
    ];

    private const CREDIT_INDICATORS = [
        'FPI', 'BGC', 'DEP', 'CR', 'CREDIT', 'CASH DEPOSIT', 'PAYMENTS IN',
    ];

    /* ------------------------------------------------------------------ *
     * Extraction
     * ------------------------------------------------------------------ */

    /**
     * @return array{pages: array<int,array{text_length:int,transactions_detected:bool,rows:int}>,
     *               rows: array<int,array<string,mixed>>, unparsed:int, unparsed_samples:array<int,string>,
     *               opening_balance:?float, closing_balance:?float, ocr:bool, pages_total:int, text:string}
     */
    public function analyse(string $path, bool $forceOcr = false): array
    {
        $parsedPages = [];
        try {
            foreach ((new Parser())->parseFile($path)->getPages() as $index => $page) {
                $parsedPages[$index + 1] = (string) $page->getText();
            }
        } catch (\Throwable $e) {
            $parsedPages = [];
        }

        $pagesTotal = max(1, count($parsedPages));
        $embedded = trim(implode("\n", $parsedPages));
        $ocr = false;
        $ocrReason = null;

        // 1. Embedded text first: it is exact. Only a statement that does not prove itself
        //    (opening + rows = closing, totals match) falls through to OCR.
        $best = $embedded !== '' ? $this->evaluatePages($parsedPages, false) : null;
        $needsOcr = $forceOcr || mb_strlen($embedded) < 50 || $best === null || !$best['proven'];

        // 2. Native text tools (pdftotext / Ghostscript): fixes PDFs whose fonts Smalot cannot decode.
        if (($best === null || !$best['proven']) && is_file($path)) {
            $native = app(InvoiceExtractorService::class)->extractNativeTextByPage($path);
            if (!empty($native) && mb_strlen(trim(implode('', $native))) > 50) {
                $candidate = $this->evaluatePages($native, false);
                if ($best === null || $this->betterThan($candidate, $best)) {
                    $best = $candidate;
                    $ocrReason = 'native_text';
                }
            }
            $needsOcr = $forceOcr || $best === null || !$best['proven'];
        }

        // 3. OCR last resort.
        if ($needsOcr) {
            $ocrReason = $forceOcr ? 'user_forced_ocr' : ($best === null ? 'embedded_text_too_short' : 'embedded_text_not_proven');
            Log::info('Bank statement OCR requested', ['path' => $path, 'reason' => $ocrReason]);

            $extractor = app(InvoiceExtractorService::class);
            $ocrPages = $extractor->extractLayoutTextByPage($path);
            if (empty($ocrPages) || mb_strlen(trim(implode("\n", $ocrPages))) === 0) {
                $ocrPages = $extractor->extractRawTextByPage($path);
            }
            if (empty($ocrPages)) {
                $blob = trim((string) $extractor->extractRawText($path));
                $ocrPages = $blob !== '' ? [1 => $blob] : [];
            }
            // Royal Bank of Scotland scans: re-read the table by word coordinates (own parser).
            if (!empty($ocrPages) && RoyalBankOfScotlandParser::matches(implode("\n", $ocrPages))) {
                $rbsPages = $extractor->extractRbsTextByPage($path);
                if (!empty($rbsPages)) {
                    $ocrPages = $rbsPages;
                }
            }
            if (!empty($ocrPages)) {
                $candidate = $this->evaluatePages($ocrPages, true);

                // A table page OCR'd as one uniform block can lose every row. Re-read just
                // this document with a column-aware page segmentation before giving up.
                if ($candidate['rows'] === []) {
                    $alt = $extractor->extractLayoutTextByPage($path, 300, 4);
                    if (!empty($alt)) {
                        $altCandidate = $this->evaluatePages($alt, true);
                        if ($this->betterThan($altCandidate, $candidate)) {
                            $candidate = $altCandidate;
                            $ocrReason .= '+psm4';
                        }
                    }
                }

                if ($best === null || $this->betterThan($candidate, $best)) {
                    $best = $candidate;
                }
            }
        }

        if ($best === null) {
            $best = $this->evaluatePages([1 => ''], false);
        }

        $parsedPages = $best['pages'];
        $ocr = $best['ocr'];
        $pagesTotal = max($pagesTotal, count($parsedPages));
        $rows = $best['rows'];
        $unparsed = $best['unparsed'];
        $samples = $best['samples'];
        $pages = $best['page_info'];

        // OCR may return one blob for the whole document: keep every real PDF page in coverage.
        if ($ocr && $pagesTotal > count($pages)) {
            for ($page = 1; $page <= $pagesTotal; $page++) {
                if (!isset($pages[$page])) {
                    $pages[$page] = ['text_length' => 0, 'transactions_detected' => false, 'rows' => 0, 'ocr_unmapped' => true];
                }
            }
            ksort($pages);
        }

        $text = implode("\n", $parsedPages);
        $opening = $best['opening'] ?? $this->figure($text, ['opening balance', 'balance brought forward', 'brought forward', 'starting balance']);
        $closing = $best['closing'] ?? $this->figure($text, ['closing balance', 'balance carried forward', 'carried forward', 'new balance']);

        // Many statements (Monzo, Starling) print a balance on every row but never label
        // the opening/closing balances: derive them from the ledger so the maths still holds.
        $derivedOpen = false; $derivedClose = false;
        $derivedOpening = null; $derivedClosing = null;
        if (($opening === null || $closing === null) && $rows !== []) {
            $running = 0.0;
            $derivedOpening = null;
            $derivedClosing = null;
            $derivedOpen = $opening === null;
            $derivedClose = $closing === null;
            foreach ($this->chronological($rows) as $row) {
                $running = round($running + (float) $row['amount'], 2);
                if ($row['balance_after'] !== null) {
                    if ($derivedOpening === null) {
                        $derivedOpening = round((float) $row['balance_after'] - $running, 2);
                    }
                    $derivedClosing = (float) $row['balance_after'];
                }
            }
            $opening ??= $derivedOpening;
            $closing ??= $derivedClosing;
        }

        $result = [
            'pages' => $pages,
            'rows' => $rows,
            'unparsed' => $unparsed,
            'unparsed_samples' => array_slice($samples, 0, 5),
            'opening_balance' => $opening,
            'closing_balance' => $closing,
            'opening_balance_source' => $opening === null ? 'none' : ($derivedOpen ? 'derived' : 'printed'),
            'closing_balance_source' => $closing === null ? 'none' : ($derivedClose ? 'derived' : 'printed'),
            'derived_opening_balance' => $derivedOpening,
            'derived_closing_balance' => $derivedClosing,
            'balances_derived' => $derivedOpen || $derivedClose,
            'ocr' => $ocr,
            'pages_total' => $pagesTotal,
            'text' => $text,
        ];
        Log::info('Bank statement analysis completed', [
            'path' => $path,
            'pages_total' => $pagesTotal,
            'page_results' => array_map(fn($page) => [
                'text_length' => $page['text_length'],
                'transactions_detected' => $page['transactions_detected'],
                'rows' => $page['rows'],
                'ocr_unmapped' => $page['ocr_unmapped'],
            ], $pages),
            'rows_extracted' => count($rows),
            'unparsed_rows' => $unparsed,
            'ocr_used' => $ocr,
            'ocr_reason' => $ocrReason,
            'opening_balance_found' => $opening !== null,
            'closing_balance_found' => $closing !== null,
        ]);
        return $result;
    }

    /**
     * Parse pages with the bank-specific parser (if one claims the document) or the generic
     * line parser, and report whether the result proves itself against printed totals.
     */
    private function evaluatePages(array $pages, bool $ocr): array
    {
        $text = implode("\n", $pages);
        $parser = ParserRegistry::detect($text);
        $rows = []; $unparsed = 0; $samples = []; $opening = null; $closing = null;
        $totalIn = null; $totalOut = null;

        if ($parser !== null) {
            $res = $parser->parseDocument($pages, $ocr);
            $rows = $res['rows'];
            $unparsed = $res['unparsed'];
            $samples = $res['samples'];
            $opening = $res['opening'];
            $closing = $res['closing'];
            $totalIn = $res['total_in'];
            $totalOut = $res['total_out'];
        } else {
            $carryDate = null; // a day can continue onto the next page
            foreach ($pages as $pageNo => $pageText) {
                $parsed = $this->parsePage((string) $pageText, (int) $pageNo, $ocr, $carryDate);
                $rows = array_merge($rows, $parsed['rows']);
                $unparsed += $parsed['unparsed'];
                $samples = array_merge($samples, $parsed['samples']);
            }
        }

        $byPage = [];
        foreach ($rows as $row) {
            $byPage[(int) $row['source_page']] = ($byPage[(int) $row['source_page']] ?? 0) + 1;
        }
        $pageInfo = [];
        foreach ($pages as $pageNo => $pageText) {
            $pageInfo[(int) $pageNo] = [
                'text_length' => mb_strlen(trim((string) $pageText)),
                'transactions_detected' => $this->looksLikeTransactions((string) $pageText) || ($byPage[(int) $pageNo] ?? 0) > 0,
                'rows' => $byPage[(int) $pageNo] ?? 0,
                'ocr_unmapped' => $ocr && count($pages) === 1,
            ];
        }

        // Statements without a dedicated parser keep the previous behaviour: embedded text is
        // trusted when it parsed cleanly; OCR is only used when the text is empty or forced.
        $proven = $parser === null && $rows !== [] && $unparsed === 0 && $this->runningBalancesHold($rows);
        if ($parser !== null && $rows !== [] && $opening !== null && $closing !== null) {
            $sum = round(array_sum(array_map(fn ($r) => (float) $r['amount'], $rows)), 2);
            $in = round(array_sum(array_map(fn ($r) => max(0.0, (float) $r['amount']), $rows)), 2);
            $out = round(-array_sum(array_map(fn ($r) => min(0.0, (float) $r['amount']), $rows)), 2);
            $balanceOk = abs(round($opening + $sum, 2) - $closing) < 0.01;
            $totalsOk = ($totalIn === null || abs($in - $totalIn) < 0.01) && ($totalOut === null || abs($out - $totalOut) < 0.01);
            // Some statements print the balance only on some rows and a scan may hold just part
            // of the statement. When the rows chain exactly to the last printed row balance, the
            // summary-box totals naturally differ - do not report that as an unreadable line.
            $lastPrinted = null;
            foreach (array_reverse($rows) as $r) {
                if (($r['balance_after'] ?? null) !== null) {
                    $lastPrinted = (float) $r['balance_after'];
                    break;
                }
            }
            $chainOk = $lastPrinted !== null && abs(round($opening + $sum, 2) - $lastPrinted) < 0.01;
            if ($totalIn !== null && !$totalsOk && !$chainOk) {
                $unparsed++;
                $samples[] = 'Statement totals do not match extracted rows: printed in/out ' . number_format($totalIn, 2, '.', '')
                    . '/' . number_format((float) $totalOut, 2, '.', '') . ' vs extracted ' . number_format($in, 2, '.', '') . '/' . number_format($out, 2, '.', '');
            }
            $proven = $balanceOk && $totalsOk && $unparsed === 0;
        }

        return [
            'pages' => $pages, 'rows' => $rows, 'unparsed' => $unparsed, 'samples' => $samples,
            'opening' => $opening, 'closing' => $closing, 'ocr' => $ocr, 'page_info' => $pageInfo,
            'proven' => $proven, 'parser' => $parser?->name(),
        ];
    }

    /** True when every printed balance follows from the previous one (gibberish never does). */
    private function runningBalancesHold(array $rows): bool
    {
        $prev = null;
        $checked = 0;
        foreach ($this->chronological($rows) as $row) {
            if ($row['balance_after'] === null) {
                continue;
            }
            if ($prev !== null) {
                $checked++;
                if (abs(round($prev + (float) $row['amount'], 2) - (float) $row['balance_after']) >= 0.01) {
                    return false;
                }
            }
            $prev = (float) $row['balance_after'];
        }
        return $checked > 0 || count($rows) >= 1 && $prev === null && $this->plausibleText($rows);
    }

    private function plausibleText(array $rows): bool
    {
        foreach ($rows as $row) {
            if (!preg_match('/[A-Za-z]{3}/', (string) $row['description'])) {
                return false;
            }
        }
        return true;
    }

    private function betterThan(array $a, array $b): bool
    {
        if ($a['proven'] !== $b['proven']) {
            return $a['proven'];
        }
        if ($a['unparsed'] !== $b['unparsed']) {
            return $a['unparsed'] < $b['unparsed'];
        }
        return count($a['rows']) > count($b['rows']);
    }

    /** @return array{rows: array<int,array<string,mixed>>, unparsed:int, samples:array<int,string>} */
    private function parsePage(string $text, int $pageNo, bool $ocr, ?Carbon &$carryDate = null): array
    {
        $rows = [];
        $unparsed = 0;
        $samples = [];
        $position = 0;
        $pendingDate = null;
        $pendingDescription = '';
        $pendingLines = 0;
        $carryDescription = '';

        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $rawLine) {
            $rawLine = trim(preg_replace('/\s+/u', ' ', (string) $rawLine) ?? '');
            if ($rawLine !== '') {
                $lines[] = $rawLine;
            }
        }

        foreach ($lines as $line) {
            // Monzo and others glue the date to the description: "30/04/2025Joseph Buckle ...".
            if (preg_match('/^(\d{2}[\/\-]\d{2}[\/\-]\d{4})(?=[^\d\s])/u', $line, $glued)) {
                $line = $glued[1] . ' ' . mb_substr($line, mb_strlen($glued[1]));
            }

            if (preg_match(self::DATE_LINE, $line, $m) && ($date = $this->date($m[1]))) {
                $tail = trim($m[2]);
                $carryDescription = '';

                // "01/04/2025 - 30/04/2025" is the statement period, not a transaction.
                if ($tail !== '' && preg_match('/\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4}/', $tail)) {
                    $pendingDate = null;
                    $pendingDescription = '';
                    $carryDate = null;
                    continue;
                }

                $carryDate = $date;

                $split = $tail === '' ? null : $this->splitAmounts($tail);
                if ($split !== null) {
                    [$description, $amount, $balance] = $split;
                    $rows[] = $this->statementRow($date, $description, $amount, $balance, $pageNo, ++$position, $ocr);
                    $pendingDate = null;
                    $pendingDescription = '';
                    continue;
                }

                // Only a bare date or a plain description starts a wrapped entry; monetary
                // summary text ("£26.07 Business Account balance") must never become a row.
                if ($tail === '' || (preg_match('/[A-Za-z]/', $tail) && !str_contains($tail, '£'))) {
                    $pendingDate = $date;
                    $pendingDescription = $tail;
                    $pendingLines = 0;
                } else {
                    $pendingDate = null;
                    $pendingDescription = '';
                }
                continue;
            }

            if ($pendingDate instanceof Carbon) {
                $split = $this->splitAmounts($line);
                if ($split !== null) {
                    [$description, $amount, $balance] = $split;
                    $description = trim($pendingDescription . ' ' . $description);
                    $rows[] = $this->statementRow($pendingDate, $description, $amount, $balance, $pageNo, ++$position, $ocr);
                    $pendingDate = null;
                    $pendingDescription = '';
                    continue;
                }
                // A summary/header line interrupted the entry: drop it instead of merging.
                if (str_contains($line, '£') || $pendingLines >= 3 || mb_strlen($pendingDescription) > 240) {
                    $pendingDate = null;
                    $pendingDescription = '';
                    continue;
                }
                $pendingDescription = trim($pendingDescription . ' ' . $line);
                $pendingLines++;
                continue;
            }

            // The bank prints the date once per day (first transaction only): later rows reuse it.
            if ($carryDate instanceof Carbon) {
                if (preg_match(self::CARRY_END, $line)) {
                    $carryDate = null;
                    $carryDescription = '';
                    continue;
                }
                if (preg_match(self::CARRY_SKIP, $line)) {
                    continue;
                }
                $split = $this->splitAmounts($line);
                if ($split !== null) {
                    [$description, $amount, $balance] = $split;
                    // The description may sit on its own line above the amount.
                    $description = trim($carryDescription . ' ' . $description);
                    $carryDescription = '';
                    // A line that is only amounts is an OCR column artefact, not a transaction.
                    if ($description === '') {
                        continue;
                    }
                    $rows[] = $this->statementRow($carryDate, $description, $amount, $balance, $pageNo, ++$position, $ocr);
                    continue;
                }
                // Wrapped row: description now, amount on one of the following lines. Keep it
                // here rather than in $pendingDate so trailing footer text is not counted unparsed.
                if (preg_match('/\p{L}/u', $line) && !str_contains($line, '£')) {
                    $carryDescription = trim($carryDescription . ' ' . $line);
                    if (mb_strlen($carryDescription) > 300) {
                        $carryDescription = '';
                    }
                }
            }

            if (preg_match('/^(\d{2}[\/\-]\d{2}[\/\-]\d{4}|\d{1,2}\s+[A-Za-z]{3,9}\s+\d{4})/', $line)
                && preg_match('/[+-]?\s*£?\s*[\d,]+\.\d{2}/', $line)) {
                $unparsed++;
                if (count($samples) < 5) {
                    $samples[] = mb_substr($line, 0, 200);
                }
            }
        }

        if ($pendingDate instanceof Carbon) {
            // A date with no amount before the page ended: something is missing.
            $unparsed++;
            if (count($samples) < 5) {
                $samples[] = mb_substr('Unfinished entry: ' . $pendingDescription, 0, 200);
            }
        }

        return ['rows' => $rows, 'unparsed' => $unparsed, 'samples' => $samples];
    }

    /** Newest-first statements (Monzo) are reversed so maths runs oldest → newest. */
    private function chronological(array $rows): array
    {
        if (count($rows) < 2) {
            return $rows;
        }
        $first = (string) ($rows[0]['transaction_date'] ?? '');
        $last = (string) ($rows[count($rows) - 1]['transaction_date'] ?? '');
        return $first > $last ? array_reverse($rows) : $rows;
    }

    private function statementRow(Carbon $date, string $description, float $amount, ?float $balance,
                                 int $pageNo, int $position, bool $ocr): array
    {
        return [
            'transaction_date' => $date->format('Y-m-d'),
            'description' => mb_substr($description !== '' ? $description : 'Unlabelled transaction', 0, 500),
            'reference' => null,
            'amount' => $amount,
            'balance_after' => $balance,
            'source_page' => $pageNo,
            'source_position' => $position,
            'extraction_source' => $ocr ? 'ocr' : 'text',
        ];
    }

    /**
     * Split a trailing amount (+ optional balance) from a description. An unsigned
     * amount is only trusted as money in when a balance column proves the layout is
     * a signed ledger; otherwise the line stays unparsed rather than guessing direction.
     *
     * @return array{0:string,1:float,2:?float}|null
     */
    private function splitAmounts(string $tail): ?array
    {
        if (!preg_match('/^(.*?)\s*((?:[+-]\s*)?£?\s*[\d,]+\.\d{2})(?:\s+((?:[+-]\s*)?£?\s*[\d,]+\.\d{2}))?$/u', $tail, $m)) {
            return null;
        }
        $description = trim($m[1]);
        $amountRaw = trim((string) $m[2]);
        $balanceRaw = isset($m[3]) && trim($m[3]) !== '' ? trim((string) $m[3]) : null;
        $balance = $balanceRaw !== null ? $this->amount($balanceRaw) : null;

        $amt = $this->amount($amountRaw);

        // Detect direction from explicit +/- sign, or from UK transaction type indicators
        if (!preg_match('/^[+-]/', $amountRaw)) {
            $upper = mb_strtoupper($description);
            $isDebit = false;
            $isCredit = false;

            foreach (self::DEBIT_INDICATORS as $deb) {
                if (preg_match('/\b' . preg_quote($deb, '/') . '\b/u', $upper)) {
                    $isDebit = true;
                    break;
                }
            }

            if (!$isDebit) {
                foreach (self::CREDIT_INDICATORS as $crd) {
                    if (preg_match('/\b' . preg_quote($crd, '/') . '\b/u', $upper)) {
                        $isCredit = true;
                        break;
                    }
                }
            }

            if ($isDebit) {
                $amt = -abs($amt);
            } elseif ($isCredit) {
                $amt = abs($amt);
            } elseif ($balance === null) {
                // No sign, no type indicator, and no balance column to prove the
                // layout — direction is a guess, so leave the line unparsed.
                return null;
            }
        }

        return [$description, $amt, $balance];
    }

    private function looksLikeTransactions(string $text): bool
    {
        return (bool) preg_match('/^(\d{2}[\/\-]\d{2}[\/\-](?:\d{4}|\d{2})|\d{1,2}\s+[A-Za-z]{3,9}\s+(?:\d{4}|\d{2}))\s+.+?[+-]?\s*£?\s*[\d,]+\.\d{2}/mu', $text);
    }

    private function figure(string $text, array $labels, bool $last = false): ?float
    {
        $pattern = '/(?:' . implode('|', array_map(fn ($label) => preg_quote($label, '/'), $labels)) . ')[^\d\-]{0,40}(-?[\d,]+\.\d{2})/iu';
        if (!preg_match_all($pattern, $text, $matches) || !$matches[1]) {
            return null;
        }
        $raw = $last ? end($matches[1]) : $matches[1][0];
        return $this->amount((string) $raw);
    }

    private function date(string $raw): ?Carbon
    {
        $raw = preg_replace('/\s+/u', ' ', trim($raw)) ?? '';
        foreach (self::DATE_FORMATS as $format) {
            try {
                $date = Carbon::createFromFormat('!' . $format, $raw);
            } catch (\Throwable $e) {
                continue;
            }
            if ($date && strcasecmp($date->format($format), $raw) === 0) {
                return $date;
            }
        }
        return null;
    }

    private function amount(string $raw): float
    {
        $value = trim(str_replace(['£', ',', ' ', "\u{a0}"], '', $raw));
        $negative = false;
        if (preg_match('/^\((.*)\)$/', $value, $m)) {
            $negative = true;
            $value = $m[1];
        }
        $value = ltrim($value, '+');
        if (str_starts_with($value, '-')) {
            $negative = true;
            $value = substr($value, 1);
        }
        $number = round((float) $value, 2);
        return $negative ? -$number : $number;
    }

    /* ------------------------------------------------------------------ *
     * Persistence & checks
     * ------------------------------------------------------------------ */

    /** Analyse the stored PDF for an import and run the full check set. */
    public function refresh(BankImport $import, ?array $analysis = null): array
    {
        $analysis ??= $this->analyseStored($import);

        $entries = DB::table('bank_entries')
            ->where('bank_import_id', $import->id)
            ->orderByRaw('COALESCE(source_page, 1)')
            ->orderByRaw('COALESCE(source_position, 0)')
            ->orderBy('id')
            ->get();

        DB::table('bank_statement_exceptions')
            ->where('bank_import_id', $import->id)
            ->whereNull('resolved_at')
            ->whereIn('code', self::AUTO_CODES)
            ->delete();

        $this->storePages($import, $analysis, $entries);
        $this->flagUnparsedRows($import, $analysis);
        if (!empty($analysis['ocr'])) {
            $this->exception($import->id, [
                'code' => 'ocr_no_page_mapping',
                'severity' => 'warning',
                'message' => 'This statement was read with OCR, which loses the page/row layout. Check every row against the original PDF before verifying.',
            ]);
        }
        // The ledger outranks a scraped summary line: when the first row carries a
        // printed balance, the opening is whatever makes that row add up. A summary
        // figure read from the wrong place used to shift every row below it.
        $analysis = $this->deriveOpeningFromFirstRow($import, $analysis, $entries);
        $entries = $this->calculateSystemBalancesAndAutofill($import, $analysis, $entries);
        [$opening, $closing, $calculated, $difference] = $this->checkBalances($import, $analysis, $entries);
        $this->checkRunningBalances($import, $entries);
        $this->flagDuplicates($import, $entries);
        $this->flagDateGap($import, $entries);

        $blocking = $this->blockingCount($import);
        $status = match (true) {
            $entries->isEmpty() => self::FAILED,
            $blocking > 0 => self::REVIEW,
            $import->verified_at !== null => self::VERIFIED,
            default => self::READY,
        };

        $balanceSource = ($analysis['opening_balance_source'] ?? 'none') === 'derived' || ($analysis['closing_balance_source'] ?? 'none') === 'derived' ? 'derived' : (($analysis['opening_balance'] !== null && $analysis['closing_balance'] !== null) ? 'printed' : 'none');
        if ($balanceSource === 'derived' && $analysis['opening_balance'] === null && $analysis['closing_balance'] === null) {
            $this->exception($import->id, [
                'code' => 'derived_balances_only',
                'severity' => 'warning',
                'message' => 'Opening and closing balances were derived from extracted rows, not read from the PDF. This is not independent proof of completeness. Verify every row against the original PDF before approving.',
                'source_value' => 'derived_opening=' . ($analysis['derived_opening_balance'] ?? 'n/a') . ' derived_closing=' . ($analysis['derived_closing_balance'] ?? 'n/a'),
            ]);
        }
        DB::table('bank_imports')->where('id', $import->id)->update([
            'verification_status' => $status,
            'pages_total' => count($analysis['pages']),
            'pages_processed' => count(array_filter($analysis['pages'], fn ($page) => $page['text_length'] > 0)),
            'opening_balance' => $opening,
            'closing_balance' => $closing,
            'calculated_closing_balance' => $calculated,
            'balance_difference' => $difference,
            'balance_source' => $balanceSource,
            'processing_status' => match ($status) {
                self::FAILED => 'manual_extraction_required',
                self::VERIFIED => 'verified',
                default => 'awaiting_verification',
            },
            'updated_at' => now(),
        ]);

        if ($status === self::FAILED && !$entries->isEmpty()) {
            // Defensive: entries exist but the status fell through to failed.
            DB::table('bank_imports')->where('id', $import->id)->update(['verification_status' => self::REVIEW]);
            $status = self::REVIEW;
        }
        if ($status === self::FAILED) {
            $this->exception($import->id, [
                'code' => 'no_transactions_extracted',
                'severity' => 'blocking',
                'message' => $analysis['rows'] === []
                    ? 'No transaction rows could be extracted from this statement.'
                    : 'Extracted rows could not be stored for this statement.',
            ]);
        }

        return [
            'status' => $status,
            'blocking' => $this->blockingCount($import),
            'warning' => $this->exceptionQuery($import)->where('severity', 'warning')->count(),
            'pages_total' => count($analysis['pages']),
            'opening_balance' => $opening,
            'closing_balance' => $closing,
            'calculated_closing_balance' => $calculated,
            'balance_difference' => $difference,
        ];
    }

    /**
     * Recalculate a statement after an accountant edits a stored row.
     *
     * Re-reading the PDF here can invoke OCR and make a one-row correction take
     * minutes. The extraction result and page coverage are already stored, so
     * retain them and only re-run the balance checks against the saved rows.
     */
    public function refreshStoredRows(BankImport $import): array
    {
        $pages = DB::table('bank_statement_pages')
            ->where('bank_import_id', $import->id)
            ->orderBy('page_no')
            ->get()
            ->mapWithKeys(fn ($page) => [(int) $page->page_no => [
                'text_length' => (int) $page->text_length,
                'transactions_detected' => $page->status !== 'empty',
                'rows' => (int) $page->extracted_rows,
                'ocr_unmapped' => $page->status === 'ocr',
            ]])
            ->all();

        return $this->refresh($import, [
            'pages' => $pages,
            'rows' => [],
            'unparsed' => 0,
            'unparsed_samples' => [],
            'opening_balance' => $import->opening_balance !== null ? (float) $import->opening_balance : null,
            'closing_balance' => $import->closing_balance !== null ? (float) $import->closing_balance : null,
            'opening_balance_source' => $import->balance_source === 'derived' ? 'derived' : 'printed',
            'closing_balance_source' => $import->balance_source === 'derived' ? 'derived' : 'printed',
            'derived_opening_balance' => null,
            'derived_closing_balance' => null,
            'ocr' => DB::table('bank_statement_exceptions')
                ->where('bank_import_id', $import->id)
                ->where('code', 'ocr_no_page_mapping')
                ->exists(),
        ]);
    }

    /**
     * Provide a temporary local file path for a stored statement PDF
     * (fetching from S3 or reading local storage) and clean up after.
     */
    private function withLocalPdf(BankImport $import, callable $callback)
    {
        if (!$import->storage_path) {
            return $callback(null);
        }

        if (Storage::disk('s3')->exists($import->storage_path)) {
            $tmpFile = tempnam(sys_get_temp_dir(), 'stmt_') . '.pdf';
            file_put_contents($tmpFile, Storage::disk('s3')->get($import->storage_path));
            try {
                return $callback($tmpFile);
            } finally {
                @unlink($tmpFile);
            }
        }

        if (Storage::disk('local')->exists($import->storage_path)) {
            return $callback(Storage::disk('local')->path($import->storage_path));
        }

        return $callback(null);
    }

    private function analyseStored(BankImport $import): array
    {
        return $this->withLocalPdf($import, function (?string $fullPath) {
            if (!$fullPath || !file_exists($fullPath)) {
                return $this->analyse('');
            }
            return $this->analyse($fullPath);
        });
    }

    /**
     * Force a full deep OCR scan of the stored statement PDF, re-extract all rows,
     * calculate running system balances, and reconcile opening/closing balances.
     */
    public function rescanWithOcr(BankImport $import): array
    {
        return $this->withLocalPdf($import, function (?string $fullPath) use ($import) {
            if (!$fullPath || !file_exists($fullPath)) {
                throw ValidationException::withMessages(['statement' => 'Original statement file is not found in cloud or local storage.']);
            }

            $analysis = $this->analyse($fullPath, true);
            $rows = $analysis['rows'];

            if (empty($rows)) {
                throw ValidationException::withMessages(['ocr' => 'OCR scan completed, but no transaction rows could be parsed from the PDF.']);
            }

            DB::transaction(function () use ($import, $rows, $analysis) {
                $approvedEntries = DB::table('bank_entries')
                    ->where('bank_import_id', $import->id)
                    ->where('reconciliation_status', 'approved')
                    ->get();
                $approvedFingerprints = $approvedEntries->pluck('line_fingerprint')->all();

                DB::table('bank_entries')
                    ->where('bank_import_id', $import->id)
                    ->where(function ($q) {
                        $q->whereNull('reconciliation_status')
                          ->orWhere('reconciliation_status', '<>', 'approved');
                    })
                    ->delete();

                $seen = [];
                foreach ($rows as $row) {
                    $key = hash('sha256', implode('|', [
                        $row['transaction_date'],
                        $row['description'],
                        $row['reference'] ?? '',
                        number_format((float) $row['amount'], 2, '.', '')
                    ]));
                    $occurrence = ($seen[$key] ?? 0) + 1;
                    $seen[$key] = $occurrence;

                    if (in_array($key, $approvedFingerprints, true)) {
                        continue;
                    }

                    $row['client_id'] = $import->client_id;
                    $row['currency'] = 'GBP';
                    $row['bank_import_id'] = $import->id;
                    $row['bank_account_id'] = $import->bank_account_id;
                    $row['line_fingerprint'] = $key;
                    $row['line_occurrence'] = $occurrence;
                    $row['status'] = 'needs_review';
                    $row['original_values'] = json_encode([
                        'transaction_date' => $row['transaction_date'],
                        'description' => $row['description'],
                        'amount' => $row['amount'],
                        'balance_after' => $row['balance_after'] ?? null,
                    ]);
                    $row['created_at'] = now();
                    $row['updated_at'] = now();
                    DB::table('bank_entries')->insert($row);
                }

                $totalCount = DB::table('bank_entries')->where('bank_import_id', $import->id)->count();
                DB::table('bank_imports')->where('id', $import->id)->update([
                    'transaction_count' => $totalCount,
                    'pages_total' => count($analysis['pages']),
                    'updated_at' => now(),
                ]);

                $this->refresh($import, $analysis);
            });

            return $analysis;
        });
    }

    private function storePages(BankImport $import, array $analysis, $entries): void
    {
        $byPage = $entries->groupBy(fn ($entry) => (int) ($entry->source_page ?? 1));
        $pageNumbers = array_unique(array_merge(array_keys($analysis['pages']), $byPage->keys()->all()));
        sort($pageNumbers);

        $rows = [];
        foreach ($pageNumbers as $pageNo) {
            $pageNo = (int) $pageNo;
            $info = $analysis['pages'][$pageNo] ?? ['text_length' => 0, 'transactions_detected' => false];
            $count = $byPage->get($pageNo)?->count() ?? 0;
            $status = 'verified';
            $note = null;

            if (($info['ocr_unmapped'] ?? false) && $pageNo > 1) {
                $status = 'ocr';
                $note = 'Scanned page: OCR text cannot be mapped back to this page. Compare it with the PDF.';
            } elseif ($info['text_length'] === 0 && $count === 0) {
                $status = 'empty';
                $note = 'No text on this page.';
            } elseif ($count === 0 && $info['transactions_detected']) {
                $status = 'review';
                $note = 'Page appears to contain transactions but no rows were extracted.';
                $this->exception($import->id, [
                    'page_no' => $pageNo,
                    'code' => 'page_without_rows',
                    'severity' => 'blocking',
                    'message' => 'Page ' . $pageNo . ' appears to contain transactions but none were extracted.',
                ]);
            } elseif ($count === 0) {
                $status = 'no_transactions';
                $note = 'No transaction rows detected on this page.';
            }

            $rows[] = [
                'bank_import_id' => $import->id,
                'page_no' => $pageNo,
                'extracted_rows' => $count,
                'text_length' => $info['text_length'],
                'status' => $status,
                'note' => $note,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        DB::table('bank_statement_pages')->where('bank_import_id', $import->id)->delete();
        if ($rows) {
            DB::table('bank_statement_pages')->insert($rows);
        }
    }

    private function flagUnparsedRows(BankImport $import, array $analysis): void
    {
        if (($analysis['unparsed'] ?? 0) < 1) {
            return;
        }
        $this->exception($import->id, [
            'code' => 'unparsed_transaction_rows',
            'severity' => 'blocking',
            'message' => $analysis['unparsed'] . ' statement line(s) looked like transactions but could not be read confidently.',
            'source_value' => implode("\n", $analysis['unparsed_samples'] ?? []),
        ]);
    }

    /** @return array{0:?float,1:?float,2:?float,3:?float} */
    private function checkBalances(BankImport $import, array $analysis, $entries): array
    {
        $opening = $analysis['opening_balance'];
        $closing = $analysis['closing_balance'];
        $sum = round($entries->sum(fn ($entry) => (float) $entry->amount), 2);
        $calculated = $opening !== null ? round($opening + $sum, 2) : null;
        $difference = ($calculated !== null && $closing !== null) ? round($calculated - $closing, 2) : null;

        if ($opening === null || $closing === null) {
            $this->exception($import->id, [
                'code' => 'balance_not_detected',
                'severity' => 'warning',
                'message' => 'Opening and/or closing balance could not be read from the PDF, so the statement total cannot be proven automatically.',
                'source_value' => 'opening=' . ($opening ?? 'n/a') . ' closing=' . ($closing ?? 'n/a'),
            ]);
        } elseif (abs($difference) >= 0.01) {
            // Some statements print the running balance only on some rows, and a scanned
            // file may contain only part of the statement. When the extracted rows chain
            // exactly to the last printed row balance, use that as the closing figure
            // instead of blocking on the (unreachable) statement summary box.
            $lastPrinted = null;
            if ($calculated !== null) {
                foreach (array_reverse($this->sortChronologically($entries, (float) $opening)) as $row) {
                    if (($row->balance_after ?? null) !== null) {
                        $lastPrinted = (float) $row->balance_after;
                        break;
                    }
                }
            }

            if ($lastPrinted !== null && abs($calculated - $lastPrinted) < 0.01) {
                $summaryClosing = $closing;
                $closing = $lastPrinted;
                $difference = 0.0;
                $this->exception($import->id, [
                    'code' => 'closing_balance_from_last_row',
                    'severity' => 'warning',
                    'message' => 'The statement summary closing balance could not be reached from the extracted rows; the rows chain exactly to the last printed row balance, so that figure was used instead. The file may contain only part of the statement.',
                    'source_value' => 'summary_closing=' . number_format($summaryClosing, 2, '.', '')
                        . ' last_row_balance=' . number_format($lastPrinted, 2, '.', '')
                        . ' calculated=' . number_format((float) $calculated, 2, '.', '')
                        . ' transactions=' . number_format($sum, 2, '.', ''),
                ]);
            } else {
                $this->exception($import->id, [
                    'code' => 'balance_mismatch',
                    'severity' => 'blocking',
                    'message' => 'Opening balance plus extracted transactions does not reach the PDF closing balance.',
                    'source_value' => 'opening=' . number_format($opening, 2, '.', '')
                        . ' transactions=' . number_format($sum, 2, '.', '')
                        . ' calculated=' . number_format((float) $calculated, 2, '.', '')
                        . ' pdf_closing=' . number_format($closing, 2, '.', '')
                        . ' difference=' . number_format((float) $difference, 2, '.', ''),
                ]);
            }
        }

        return [$opening, $closing, $calculated, $difference];
    }

    private function isNewestFirst(array $rows, ?float $openingBalance): bool
    {
        if (count($rows) < 2) {
            return false;
        }
        $first = is_array($rows[0]) ? ($rows[0]['transaction_date'] ?? '') : ($rows[0]->transaction_date ?? '');
        $last = is_array($rows[count($rows) - 1]) ? ($rows[count($rows) - 1]['transaction_date'] ?? '') : ($rows[count($rows) - 1]->transaction_date ?? '');
        if ($first !== '' && $last !== '' && $first !== $last) {
            return (string) $first > (string) $last;
        }
        $firstBal = is_array($rows[0]) ? ($rows[0]['balance_after'] ?? null) : ($rows[0]->balance_after ?? null);
        $lastBal = is_array($rows[count($rows) - 1]) ? ($rows[count($rows) - 1]['balance_after'] ?? null) : ($rows[count($rows) - 1]->balance_after ?? null);
        if ($openingBalance !== null && $firstBal !== null && $lastBal !== null) {
            $firstDiff = abs((float) $firstBal - $openingBalance);
            $lastDiff = abs((float) $lastBal - $openingBalance);
            return $lastDiff < $firstDiff;
        }
        return false;
    }

    /**
     * Return entries oldest → newest for balance maths and display.
     *
     * Extracted rows keep their statement serial (page/position) order, reversed
     * when the statement is printed newest-first. Manually added rows have no
     * PDF page (source_page NULL), so page order would drop them to the top of
     * the list regardless of date and shift every later system balance by their
     * amount. They are therefore inserted by transaction_date instead: after
     * every row dated on or before them, before the first later-dated row.
     *
     * @param  mixed  $entries  Collection or array of entry objects.
     * @return array<int, object>
     */
    public function sortChronologically($entries, ?float $opening = null): array
    {
        $rows = (is_array($entries) ? $entries : $entries->values()->all());
        if (count($rows) < 2) {
            return $rows;
        }

        $statement = [];
        $manual = [];
        foreach ($rows as $row) {
            if (($row->source_page ?? null) === null) {
                $manual[] = $row;
            } else {
                $statement[] = $row;
            }
        }

        $chronological = $this->isNewestFirst($statement, $opening)
            ? array_reverse($statement)
            : $statement;

        if (!$manual) {
            return $chronological;
        }

        usort($manual, fn ($a, $b) => strcmp(substr((string) ($a->transaction_date ?? ''), 0, 10), substr((string) ($b->transaction_date ?? ''), 0, 10))
            ?: ((int) ($a->id ?? 0) <=> (int) ($b->id ?? 0)));

        foreach ($manual as $row) {
            $date = substr((string) ($row->transaction_date ?? ''), 0, 10);
            $at = count($chronological);
            foreach ($chronological as $i => $current) {
                if (substr((string) ($current->transaction_date ?? ''), 0, 10) > $date) {
                    $at = $i;
                    break;
                }
            }
            array_splice($chronological, $at, 0, [$row]);
        }

        return $chronological;
    }

    /**
     * Opening balance taken from the first row's printed balance instead of the
     * statement summary text.
     *
     * The summary figure is the only number in the import that is not backed by
     * another number: a mis-scrape (a row balance read as the opening) silently
     * shifts the whole running-balance column and every gap badge with it. The
     * first printed balance minus its own amount is self-correcting, so it wins
     * whenever the two disagree. The disagreement is kept in the audit trail so
     * a statement that really is missing leading rows is still visible.
     */
    private function deriveOpeningFromFirstRow(BankImport $import, array $analysis, $entries): array
    {
        if (count($entries) === 0) {
            return $analysis;
        }

        $printed = $analysis['opening_balance'] ?? null;
        $chronological = $this->sortChronologically($entries, $printed !== null ? (float) $printed : null);

        $anchor = null;
        foreach ($chronological as $row) {
            if (($row->balance_after ?? null) !== null && ($row->amount ?? null) !== null) {
                $anchor = $row;
                break;
            }
        }
        if ($anchor === null) {
            return $analysis;
        }

        $derived = round((float) $anchor->balance_after - (float) $anchor->amount, 2);
        if ($printed !== null && abs((float) $printed - $derived) < 0.01) {
            return $analysis;
        }

        $analysis['opening_balance'] = $derived;
        $analysis['opening_balance_source'] = 'derived';

        // Not an AUTO_CODES entry: it fires once, when the anchor changes, and then
        // the stored opening matches the ledger so it leaves a single audit note.
        $this->exception($import->id, [
            'code' => 'opening_balance_from_first_row',
            'severity' => 'warning',
            'message' => 'The opening balance was taken from the first row\'s printed balance instead of the statement summary, so the running balance follows the rows.',
            'source_value' => 'summary=' . ($printed !== null ? number_format((float) $printed, 2, '.', '') : 'n/a')
                . ' derived=' . number_format($derived, 2, '.', ''),
        ]);

        return $analysis;
    }

    private function calculateSystemBalancesAndAutofill(BankImport $import, array $analysis, $entries)
    {
        if ($entries->isEmpty()) {
            return $entries;
        }

        $opening = $analysis['opening_balance'] ?? ($import->opening_balance !== null ? (float) $import->opening_balance : null);
        $chronological = $this->sortChronologically($entries, $opening);

        if ($opening === null) {
            // Opening = first *printed* balance − everything up to and including
            // that row. Manual rows before it count in the cumulative total, but
            // a manual row’s own derived balance must never anchor the opening
            // (it was computed from the opening in the first place).
            $cumulative = 0.0;
            foreach ($chronological as $item) {
                if ($item->amount !== null) {
                    $cumulative = round($cumulative + (float) $item->amount, 2);
                }
                if (($item->source_page ?? null) !== null && $item->balance_after !== null && $item->amount !== null) {
                    $opening = round((float) $item->balance_after - $cumulative, 2);
                    break;
                }
            }
        }

        $running = $opening !== null ? (float) $opening : null;
        $prevBalance = $opening !== null ? (float) $opening : null;
        $balanceUpdates = [];

        foreach ($chronological as $entry) {
            $hasPdfBalance = $entry->balance_after !== null;
            $pdfBalance = $hasPdfBalance ? (float) $entry->balance_after : null;
            $amt = $entry->amount !== null ? (float) $entry->amount : null;
            $isManual = ($entry->source_page ?? null) === null;
            $prevBefore = $prevBalance;

            // 1. RECONCILE SIGN & AUTOFILL AGAINST BALANCE DELTA:
            // Extracted rows only. Manual rows have no printed balance to infer
            // from — and once their balance is auto-filled, running this check
            // would compare the derived balance against the amount and can flip
            // a corrected amount back.
            if (!$isManual && $prevBalance !== null && $hasPdfBalance) {
                $delta = round($pdfBalance - $prevBalance, 2);

                if ($amt === null || ($amt == 0.0 && abs($delta) >= 0.01)) {
                    $amt = $delta;
                    $entry->amount = $delta;
                } elseif (abs(abs($amt) - abs($delta)) < 0.01) {
                    // Magnitude matches the balance change, ensure correct direction sign (+/-)
                    if ($delta < 0 && $amt > 0) {
                        $amt = -$amt;
                        $entry->amount = $amt;
                    } elseif ($delta > 0 && $amt < 0) {
                        $amt = abs($amt);
                        $entry->amount = $amt;
                    }
                }
            }

            // 2. SYSTEM BALANCE CALCULATION: running from opening balance
            if ($running !== null && $amt !== null) {
                $running = round($running + $amt, 2);
            } elseif ($hasPdfBalance) {
                $running = $pdfBalance;
            }

            $entry->system_balance = $running;

            // Manually added / non-PDF rows have no printed PDF balance
            // (source_page NULL). Derive it from the *previous row’s* balance
            // at this chronological position, so it follows its neighbours —
            // not the opening total, which would hide an earlier gap.
            // Recomputed every refresh (including NULL) so amount/date edits
            // never leave a stale balance behind.
            $update = ['system_balance' => $running];
            if ($isManual && !$hasPdfBalance) {
                if ($prevBefore !== null && $amt !== null) {
                    $manualBalance = round($prevBefore + $amt, 2);
                } elseif ($running !== null) {
                    $manualBalance = $running;
                } else {
                    $manualBalance = null;
                }
                $entry->balance_after = $manualBalance;
                $update['balance_after'] = $manualBalance;
            }
            $balanceUpdates[] = [
                'id' => $entry->id,
                // MySQL rejects the insert half of an upsert when a NOT NULL column without a
                // default is missing, even though the row already exists (SQLSTATE 1364 on
                // client_id). These columns are only used if the row is inserted; the update
                // list below still touches amount/balances only.
                'client_id' => $entry->client_id,
                'bank_import_id' => $entry->bank_import_id,
                'transaction_date' => substr((string) $entry->transaction_date, 0, 10),
                'description' => $entry->description,
                'amount' => $entry->amount,
                'balance_after' => $entry->balance_after,
                'system_balance' => $running,
                'updated_at' => now(),
            ];

            $prevBalance = $isManual && ($entry->balance_after !== null)
                ? (float) $entry->balance_after
                : ($hasPdfBalance ? $pdfBalance : $running);
        }

        if ($balanceUpdates) {
            DB::table('bank_entries')->upsert(
                $balanceUpdates,
                ['id'],
                ['amount', 'balance_after', 'system_balance', 'updated_at']
            );
        }

        return $entries;
    }

    private function checkRunningBalances(BankImport $import, $entries): void
    {
        $rows = $this->sortChronologically($entries, $import->opening_balance !== null ? (float) $import->opening_balance : null);

        $previous = null;
        $between = 0.0; // amounts of rows without a printed balance since the last printed one
        foreach ($rows as $entry) {
            if ($entry->balance_after === null) {
                $between += (float) ($entry->amount ?? 0);
                continue;
            }
            $balance = (float) $entry->balance_after;
            if ($previous !== null && abs(round($previous + $between + (float) $entry->amount, 2) - $balance) >= 0.01) {
                $this->exception($import->id, [
                    'bank_entry_id' => $entry->id,
                    'page_no' => $entry->source_page,
                    'code' => 'running_balance_mismatch',
                    'severity' => 'blocking',
                    'message' => 'Running balance does not follow from the previous row on page ' . ($entry->source_page ?? 1) . '.',
                    'source_value' => 'previous=' . number_format($previous, 2, '.', '')
                        . ' between=' . number_format($between, 2, '.', '')
                        . ' amount=' . number_format((float) $entry->amount, 2, '.', '')
                        . ' balance=' . number_format($balance, 2, '.', '')
                        . ' system_balance=' . number_format((float) ($entry->system_balance ?? 0), 2, '.', ''),
                ]);
            }
            $previous = $balance;
            $between = 0.0;
        }
    }

    private function flagDuplicates(BankImport $import, $entries): void
    {
        $groups = $entries->groupBy(fn ($entry) => $entry->transaction_date
            . '|' . mb_strtolower(trim((string) $entry->description))
            . '|' . number_format((float) $entry->amount, 2, '.', ''));

        foreach ($groups as $key => $rows) {
            if ($rows->count() < 2) {
                continue;
            }
            foreach ($rows as $row) {
                $this->exception($import->id, [
                    'bank_entry_id' => $row->id,
                    'page_no' => $row->source_page,
                    'code' => 'possible_duplicate',
                    'severity' => 'warning',
                    'message' => 'This row appears ' . $rows->count() . ' times with the same date, description and amount. Confirm it is a genuine repeat payment.',
                    'source_value' => $key,
                ]);
            }
        }
    }

    private function flagDateGap(BankImport $import, $entries): void
    {
        $dates = $entries->pluck('transaction_date')
            ->filter()
            ->map(fn ($date) => Carbon::parse($date)->startOfDay())
            ->sort()
            ->values();

        if ($dates->count() < 3) {
            return;
        }
        $span = $dates->first()->diffInDays($dates->last());
        if ($span < 45) {
            return;
        }
        for ($i = 1; $i < $dates->count(); $i++) {
            if ($dates->get($i - 1)->diffInDays($dates->get($i)) > 35) {
                $this->exception($import->id, [
                    'code' => 'statement_period_gap',
                    'severity' => 'warning',
                    'message' => 'There is a gap of more than 35 days between statement rows (' . $dates->get($i - 1)->toDateString() . ' to ' . $dates->get($i)->toDateString() . '). Check no page is missing.',
                ]);
                return;
            }
        }
    }

    /* ------------------------------------------------------------------ *
     * Verification gate
     * ------------------------------------------------------------------ */

    public function verify(BankImport $import, int $actorId, ?string $note = null): array
    {
        $blocking = $this->blockingCount($import);
        if ($blocking > 0) {
            throw ValidationException::withMessages([
                'verification' => $blocking . ' blocking statement exception(s) must be resolved before this statement can be verified.',
            ]);
        }
        // Warnings are advisory: duplicates, OCR provenance and similar findings
        // are shown for the accountant to review, but only blocking exceptions
        // stop a statement from being verified.
        // OCR or derived balances require full row-level verification.
        // OCR provenance is independent of whether an accountant acknowledged its warning.
        // Acknowledgement must never bypass mandatory row-by-row verification.
        $ocrUsed = DB::table('bank_statement_exceptions')
            ->where('bank_import_id', $import->id)
            ->where('code', 'ocr_no_page_mapping')
            ->exists();
        $derivedOnly = DB::table('bank_imports')->where('id', $import->id)->value('balance_source') === 'derived';
        if (($ocrUsed || $derivedOnly) && $import->verification_status !== self::VERIFIED) {
            $verifiedRows = DB::table('bank_entries')->where('bank_import_id', $import->id)->whereNotNull('verified_at')->count();
            $totalRows = DB::table('bank_entries')->where('bank_import_id', $import->id)->count();
            if ($verifiedRows < $totalRows) {
                throw ValidationException::withMessages([
                    'verification' => 'This statement requires full row-level verification (OCR or derived balances). Verify all ' . $totalRows . ' rows before verifying.',
                ]);
            }
        }
        $rows = DB::table('bank_entries')->where('bank_import_id', $import->id)->count();
        if ($rows === 0) {
            throw ValidationException::withMessages([
                'verification' => 'This statement has no extracted rows, so it cannot be verified.',
            ]);
        }

        DB::table('bank_imports')->where('id', $import->id)->update([
            'verification_status' => self::VERIFIED,
            'processing_status' => 'verified',
            'verified_by' => $actorId,
            'verified_at' => now(),
            'verification_note' => $note,
            'updated_at' => now(),
        ]);

        return ['status' => self::VERIFIED, 'rows' => $rows];
    }

    /** Statement edits reopen verification: the accountant must confirm the corrected rows again. */
    public function reopen(BankImport $import): void
    {
        DB::table('bank_imports')->where('id', $import->id)->update([
            'verification_status' => self::REVIEW,
            'processing_status' => 'awaiting_verification',
            'verified_by' => null,
            'verified_at' => null,
            'updated_at' => now(),
        ]);
    }

    public function blockingCount(BankImport $import): int
    {
        // Every unresolved exception saved as blocking counts here.
        // The previous allow-list (balance_mismatch / derived_balances_only /
        // no_transactions_extracted) silently ignored blocking exceptions for
        // unparsed rows, missing pages and broken running balances.
        return $this->exceptionQuery($import)
            ->where('severity', 'blocking')
            ->count();
    }

    public function exceptionQuery(BankImport $import)
    {
        return DB::table('bank_statement_exceptions')
            ->where('bank_import_id', $import->id)
            ->whereNull('resolved_at');
    }

    private function exception(int $importId, array $data): void
    {
        // A check the accountant explicitly resolved is a decision: the very same
        // finding must not be raised again by the next check run (resolving an
        // exception itself triggers a refresh, which is why it used to reappear
        // instantly). It is re-raised only when the figures or scope change, so a
        // different discrepancy is still caught.
        $code = $data['code'] ?? null;
        if ($code !== null && in_array($code, self::AUTO_CODES, true)) {
            $existing = DB::table('bank_statement_exceptions')
                ->where('bank_import_id', $importId)
                ->where('code', $code)
                ->where(fn ($q) => empty($data['bank_entry_id'])
                    ? $q->whereNull('bank_entry_id')
                    : $q->where('bank_entry_id', $data['bank_entry_id']))
                ->where(fn ($q) => empty($data['page_no'])
                    ? $q->whereNull('page_no')
                    : $q->where('page_no', $data['page_no']))
                ->where(fn ($q) => ($data['source_value'] ?? null) === null
                    ? $q->whereNull('source_value')
                    : $q->where('source_value', $data['source_value']))
                ->where(fn ($q) => $q->whereNotNull('resolved_at')->orWhereNotNull('acknowledged_at'))
                ->exists();
            if ($existing) {
                return;
            }
        }

        DB::table('bank_statement_exceptions')->insert(array_merge([
            'bank_import_id' => $importId,
            'bank_entry_id' => null,
            'page_no' => null,
            'severity' => 'blocking',
            'source_value' => null,
            'resolved_by' => null,
            'resolved_at' => null,
            'resolution' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ], $data));
    }

    public function isVerified(BankImport $import): bool
    {
        return $import->verification_status === self::VERIFIED;
    }
}