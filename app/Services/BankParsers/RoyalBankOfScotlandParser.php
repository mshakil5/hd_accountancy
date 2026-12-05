<?php

namespace App\Services\BankParsers;

/**
 * Royal Bank of Scotland statements ("Date | Details | Withdrawn | Paid In | Balance").
 *
 * Every row prints its own date and a running balance, so the balance chain proves each
 * row. Scanned statements are often skewed, so OCR input is read from word coordinates
 * (textFromTsv): the page is de-skewed, columns are located from the header, and each
 * transaction is emitted as one "RBS|date|details|withdrawn|paid in|balance" line.
 * Plain text (digital PDFs) is handled too.
 */
class RoyalBankOfScotlandParser extends AbstractStatementParser
{
    private const TYPES = [
        'Automated Credit', 'Automated Debit', 'OnLine Transaction', 'Online Transaction', 'ATM Transaction',
        'Card Transaction', 'Post Office Counter', 'Direct Debit', 'Standing Order', 'Transfer', 'Charges',
        'Interest', 'DEBIT', 'CREDIT', 'Cheque', 'Bank Giro Credit',
    ];

    private const NOISE_LINE = [
        '/^sort\s?code\b/i', '/^page\s+\d+\s+of\s+\d+/i', '/^the royal bank of scotland/i',
        '/^authorised by the prudential/i', '/^financial services firm/i', '/^date\s+details\b/i',
        '/^statement of account/i', '/^period covered/i', '/^branch sort/i', '/^account number/i',
    ];

    private const END_LINE = '/^(important information about|dispute resolution)/i';

    public function name(): string
    {
        return 'Royal Bank of Scotland';
    }

    public function canHandle(string $text, array $meta = []): bool
    {
        return self::matches($text);
    }

    /** True when the text (OCR or embedded) is a Royal Bank of Scotland statement. */
    public static function matches(string $text): bool
    {
        $h = mb_strtolower($text);
        if (str_contains($h, 'rbs|')) {
            return true;
        }
        if (!preg_match('/royal\s+bank\s+of\s+scotland/u', $h)) {
            return false;
        }
        if (preg_match('/national\s+westminster\s+bank/u', $h)) {
            return false;
        }
        return (bool) preg_match('/sc083026|registered\s+in\s+scotland/u', $h);
    }

    /* ------------------------------------------------------------------ *
     * Parsing
     * ------------------------------------------------------------------ */

    public function parseDocument(array $pages, bool $fromOcr = false): array
    {
        $structured = false;
        foreach ($pages as $text) {
            if (str_contains((string) $text, 'RBS|')) {
                $structured = true;
                break;
            }
        }

        [$tx, $unparsed, $samples] = $structured ? $this->readStructured($pages) : $this->readPlain($pages);
        [$rows, $opening, $closing, $bad, $badSamples] = $this->resolve($tx);

        return $this->result(
            $this->finalise($rows, $fromOcr),
            $unparsed + $bad,
            array_merge($samples, $badSamples),
            $opening,
            $closing
        );
    }

    /** @return array{0:array<int,array>,1:int,2:array<int,string>} */
    private function readStructured(array $pages): array
    {
        $tx = [];
        $unparsed = 0;
        $samples = [];
        $frag = null;

        $dropFrag = function () use (&$frag, &$unparsed, &$samples) {
            if ($frag !== null) {
                $unparsed++;
                if (count($samples) < 5) {
                    $samples[] = mb_substr('Row without amount ' . $frag['date'] . ' ' . $frag['desc'], 0, 200);
                }
                $frag = null;
            }
        };

        foreach ($pages as $pageNo => $text) {
            foreach (preg_split('/\R/u', (string) $text) ?: [] as $line) {
                $line = trim($line);
                if (str_starts_with($line, 'RBS-FRAG|')) {
                    $f = explode('|', $line, 3);
                    $dropFrag();
                    $frag = ['page' => (int) $pageNo, 'date' => $f[1] ?? '', 'desc' => trim($f[2] ?? '')];
                    continue;
                }
                if (!str_starts_with($line, 'RBS|')) {
                    continue;
                }
                $f = explode('|', $line, 6);
                if (count($f) < 6) {
                    $unparsed++;
                    continue;
                }
                $desc = trim($f[2]);
                $date = $f[1];
                if ($frag !== null) {
                    if ($frag['date'] === $date) {
                        $desc = self::cleanDesc($this->joinContinuation($frag['desc'], $desc));
                        $frag = null;
                    } else {
                        $dropFrag();
                    }
                }
                $w = $this->num($f[3]);
                $p = $this->num($f[4]);
                $b = $this->num($f[5]);
                $a = null;
                $s = 0;
                if ($w !== null && $p === null) {
                    $a = $w;
                    $s = -1;
                } elseif ($p !== null && $w === null) {
                    $a = $p;
                    $s = 1;
                }
                $tx[] = ['page' => (int) $pageNo, 'date' => $date, 'desc' => $desc, 'a' => $a, 's' => $s, 'b' => $b];
            }
        }
        $dropFrag();

        return [$tx, $unparsed, $samples];
    }

    /** @return array{0:array<int,array>,1:int,2:array<int,string>} */
    private function readPlain(array $pages): array
    {
        $tx = [];
        $unparsed = 0;
        $samples = [];
        $cur = null;

        $flush = function () use (&$cur, &$tx, &$unparsed, &$samples) {
            if ($cur === null) {
                return;
            }
            $rest = trim($cur['rest']);
            $money = '(?<![\d.,])\d{1,3}(?:,\d{3})*\.\d{2}(?![\d])|(?<![\d.,])\d+\.\d{2}(?![\d])';
            preg_match_all('/' . $money . '/u', $rest, $mm, PREG_OFFSET_CAPTURE);
            $hits = $mm[0];
            if (count($hits) < 1) {
                $unparsed++;
                if (count($samples) < 5) {
                    $samples[] = mb_substr($cur['date'] . ' ' . $rest, 0, 200);
                }
                $cur = null;
                return;
            }
            $b = $this->num($hits[count($hits) - 1][0]);
            $a = count($hits) >= 2 ? $this->num($hits[count($hits) - 2][0]) : null;
            $cut = count($hits) >= 2 ? $hits[count($hits) - 2][1] : $hits[0][1];
            $desc = trim(substr($rest, 0, $cut));
            $tx[] = ['page' => $cur['page'], 'date' => $cur['date'], 'desc' => $desc, 'a' => $a, 's' => 0, 'b' => $b];
            $cur = null;
        };

        foreach ($pages as $pageNo => $text) {
            foreach (preg_split('/\R/u', (string) $text) ?: [] as $raw) {
                $line = $this->clean((string) $raw);
                if ($line === '') {
                    continue;
                }
                if (preg_match(self::END_LINE, $line)) {
                    $flush();
                    continue;
                }
                if (preg_match('#^(\d{2}/\d{2}/\d{4})\s+(.*)$#u', $line, $m)) {
                    $flush();
                    $cur = ['page' => (int) $pageNo, 'date' => $m[1], 'rest' => $m[2]];
                    continue;
                }
                if ($cur === null || $this->isNoise($line)) {
                    continue;
                }
                $cur['rest'] .= ' ' . $line;
            }
        }
        $flush();

        return [$tx, $unparsed, $samples];
    }

    /**
     * Turn raw rows into proven rows using the running balance.
     *
     * @return array{0:array<int,array>,1:?float,2:?float,3:int,4:array<int,string>}
     */
    private function resolve(array $tx): array
    {
        $n = count($tx);
        $out = [];
        $bad = 0;
        $samples = [];
        $prev = null;
        $opening = null;
        $lastDate = null;

        $note = function (string $why, array $r) use (&$bad, &$samples) {
            $bad++;
            if (count($samples) < 5) {
                $samples[] = mb_substr($why . ' ' . $r['date'] . ' ' . $r['desc'], 0, 200);
            }
        };

        // Does the next row chain from this balance? (true when it cannot be checked)
        $nextOk = function (int $i, float $startBal) use ($tx, $n): bool {
            $j = $i + 1;
            if ($j >= $n || $tx[$j]['b'] === null || $tx[$j]['a'] === null) {
                return true;
            }
            return abs(abs(round($tx[$j]['b'] - $startBal, 2)) - $tx[$j]['a']) < 0.005;
        };

        for ($i = 0; $i < $n; $i++) {
            $r = $tx[$i];
            $a = $r['a'];
            $s = $r['s'];
            $b = $r['b'];

            $date = $this->isoDate($r['date'], $lastDate);
            if ($date['repaired']) {
                $note('Date could not be read', $r);
            }
            $lastDate = $date['iso'];

            if ($a === null && $b === null) {
                $note('Row has no amount', $r);
                continue;
            }

            $sign = $s;
            $abs = $a;
            $bal = $b;

            if ($prev === null) {
                // First row: the statement prints no opening balance, so derive it.
                if ($s === 0) {
                    $sign = preg_match('/^(automated credit|credit|interest|transfer)/i', $r['desc']) ? 1 : -1;
                }
                if ($bal === null && $abs !== null && $i + 1 < $n && $tx[$i + 1]['b'] !== null && $tx[$i + 1]['a'] !== null) {
                    // balance after this row is whatever the next row started from
                    $next = $tx[$i + 1];
                    $bal = $next['s'] !== 0 ? round($next['b'] - $next['s'] * $next['a'], 2) : null;
                }
                if ($abs === null && $bal !== null) {
                    $abs = 0.0;
                    $note('First row amount missing', $r);
                }
                if ($bal === null) {
                    $note('First row balance missing', $r);
                    $bal = 0.0;
                }
                $opening = round($bal - $sign * (float) $abs, 2);
            } else {
                $delta = $bal !== null ? round($bal - $prev, 2) : null;

                if ($bal !== null && $abs !== null && abs(abs($delta) - $abs) < 0.005) {
                    $sign = $delta < 0 ? -1 : ($delta > 0 ? 1 : ($s ?: 1));
                } elseif ($bal !== null && $abs === null) {
                    $abs = abs($delta);
                    $sign = $delta < 0 ? -1 : 1;
                } elseif ($bal === null && $abs !== null) {
                    if ($s === 0) {
                        $s = preg_match('/^(automated credit|credit|interest)/i', $r['desc']) ? 1 : -1;
                        $note('Direction guessed', $r);
                    }
                    $sign = $s;
                    $bal = round($prev + $sign * $abs, 2);
                } else {
                    // printed amount and balance disagree: one of them was misread
                    if ($nextOk($i, (float) $bal)) {
                        $abs = abs($delta);
                        $sign = $delta < 0 ? -1 : 1;
                    } elseif ($s !== 0 && $nextOk($i, round($prev + $s * $abs, 2))) {
                        $sign = $s;
                        $bal = round($prev + $s * $abs, 2);
                    } else {
                        $note('Balance does not follow previous row', $r);
                        $abs = abs($delta);
                        $sign = $delta < 0 ? -1 : 1;
                    }
                }
            }

            $out[] = [
                'page' => $r['page'],
                'date' => $date['iso'],
                'desc' => $r['desc'],
                'abs' => (float) $abs,
                'sign' => $sign,
                'balance' => $bal,
            ];
            $prev = $bal;
        }

        $closing = $prev;

        return [$out, $opening, $closing, $bad, $samples];
    }

    /* ------------------------------------------------------------------ *
     * Helpers
     * ------------------------------------------------------------------ */

    /** @return array{iso:string,repaired:bool} */
    private function isoDate(string $raw, ?string $fallback): array
    {
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', trim($raw), $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            $iso = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
            // Rows are chronological: a date that jumps backwards was misread.
            if ($fallback === null || $iso >= $fallback) {
                return ['iso' => $iso, 'repaired' => false];
            }
        }
        return ['iso' => $fallback ?? '1970-01-01', 'repaired' => true];
    }

    private function num(string $raw): ?float
    {
        $raw = trim($raw);
        if ($raw === '' || !preg_match('/^-?(?:\d{1,3}(?:,\d{3})+|\d+)\.\d{2}$/', $raw)) {
            return null;
        }
        return $this->toFloat($raw);
    }

    private function joinContinuation(string $first, string $second): string
    {
        foreach (self::TYPES as $type) {
            $re = '/^' . preg_quote($type, '/') . '\s*/iu';
            if (preg_match($re, $first) && preg_match($re, $second)) {
                $second = preg_replace($re, '', $second) ?? $second;
                break;
            }
        }
        return trim($first . ' ' . $second);
    }

    private function isNoise(string $line): bool
    {
        foreach (self::NOISE_LINE as $re) {
            if (preg_match($re, $line)) {
                return true;
            }
        }
        return false;
    }

    /* ------------------------------------------------------------------ *
     * OCR geometry: Tesseract TSV -> "RBS|..." lines
     * ------------------------------------------------------------------ */

    /**
     * Rebuild the transaction table of one scanned page from Tesseract TSV word boxes.
     * Handles skewed scans (de-skews by the median text-line slope) and reads the
     * Withdrawn / Paid In / Balance columns from the header position on that page.
     */
    public static function textFromTsv(string $tsv): string
    {
        $words = [];
        $pageW = 0;
        $pageH = 0;
        foreach (preg_split('/\R/', $tsv) ?: [] as $i => $row) {
            if ($i === 0 || $row === '') {
                continue;
            }
            $c = explode("\t", $row);
            if (count($c) < 12) {
                continue;
            }
            if ((int) $c[0] === 1) {
                $pageW = (int) $c[8];
                $pageH = (int) $c[9];
                continue;
            }
            if ((int) $c[0] !== 5) {
                continue;
            }
            $t = trim($c[11]);
            if ($t === '' || (float) $c[10] < 0) {
                continue;
            }
            $words[] = ['x' => (int) $c[6], 'y' => (int) $c[7], 'w' => (int) $c[8], 'h' => (int) $c[9], 't' => $t,
                'ln' => $c[2] . '.' . $c[3] . '.' . $c[4]];
        }
        if (!$words) {
            return 'Royal Bank of Scotland';
        }
        if ($pageW <= 0) {
            $pageW = max(array_map(fn ($w) => $w['x'] + $w['w'], $words));
        }
        if ($pageH <= 0) {
            $pageH = max(array_map(fn ($w) => $w['y'] + $w['h'], $words));
        }

        // --- de-skew -------------------------------------------------
        $byLine = [];
        foreach ($words as $w) {
            $byLine[$w['ln']][] = $w;
        }
        $slopes = [];
        foreach ($byLine as $ws) {
            if (count($ws) < 4) {
                continue;
            }
            usort($ws, fn ($a, $b) => $a['x'] <=> $b['x']);
            $a = $ws[0];
            $b = $ws[count($ws) - 1];
            $dx = ($b['x'] + $b['w'] / 2) - ($a['x'] + $a['w'] / 2);
            if ($dx < 300) {
                continue;
            }
            $slopes[] = (($b['y'] + $b['h'] / 2) - ($a['y'] + $a['h'] / 2)) / $dx;
        }
        $slope = 0.0;
        if (count($slopes) >= 6) {
            sort($slopes);
            $slope = $slopes[(int) (count($slopes) / 2)];
            if (abs($slope) > 0.12 || abs($slope) < 0.0015) {
                $slope = 0.0;
            }
        }
        $theta = atan($slope);
        $cos = cos($theta);
        $sin = sin($theta);
        $rot = fn (float $px, float $py): array => [$px * $cos + $py * $sin, -$px * $sin + $py * $cos];

        foreach ($words as &$w) {
            [$w['lx'], $ly] = $rot($w['x'], $w['y'] + $w['h'] / 2);
            [$w['rx'], $ry] = $rot($w['x'] + $w['w'], $w['y'] + $w['h'] / 2);
            $w['cy'] = ($ly + $ry) / 2;
        }
        unset($w);

        $heights = array_column($words, 'h');
        sort($heights);
        $tol = max(6.0, $heights[(int) (count($heights) / 2)] * 0.6);

        // --- header: column anchors ---------------------------------
        $hdr = ['w' => null, 'p' => null, 'b' => null, 'd' => null];
        foreach ($words as $idx => $w) {
            $t = $w['t'];
            if ($hdr['w'] === null && preg_match('/^w[il1]thdr/i', $t)) {
                $hdr['w'] = $w;
            } elseif ($hdr['p'] === null && preg_match('/^paid/i', $t)) {
                $hdr['p'] = $w;
                if (preg_match('/^paid$/i', $t)) {
                    foreach ($words as $o) {
                        if (abs($o['cy'] - $w['cy']) < $tol && $o['lx'] > $w['rx'] && $o['lx'] - $w['rx'] < 60 && preg_match('/^[il1]n$/i', $o['t'])) {
                            $hdr['p']['rx'] = $o['rx'];
                            break;
                        }
                    }
                }
            } elseif ($hdr['b'] === null && preg_match('/^balanc/i', $t) && $w['lx'] > $pageW * 0.6) {
                $hdr['b'] = $w;
            } elseif ($hdr['d'] === null && preg_match('/^date$/i', $t) && $w['lx'] < $pageW * 0.3) {
                $hdr['d'] = $w;
            }
        }
        $aw = $hdr['w'] ? $hdr['w']['rx'] + 4 : null;
        $ap = $hdr['p'] ? $hdr['p']['rx'] + 4 : null;
        $ab = $hdr['b'] ? $hdr['b']['rx'] + 4 : null;
        $gapWP = 284.0;
        $gapPB = 332.0;
        if ($aw !== null && $ap !== null) {
            $gapWP = $ap - $aw;
        }
        if ($ap !== null && $ab !== null) {
            $gapPB = $ab - $ap;
        }
        if ($aw === null) {
            $aw = $ap !== null ? $ap - $gapWP : ($ab !== null ? $ab - $gapPB - $gapWP : $pageW * 0.650);
        }
        if ($ap === null) {
            $ap = $aw + $gapWP;
        }
        if ($ab === null) {
            $ab = $ap + $gapPB;
        }
        $dateLeft = $hdr['d'] ? $hdr['d']['lx'] : $pageW * 0.11;
        $hdrY = null;
        foreach (['w', 'p', 'b', 'd'] as $k) {
            if ($hdr[$k]) {
                $hdrY = $hdrY === null ? $hdr[$k]['cy'] : min($hdrY, $hdr[$k]['cy']);
            }
        }

        // --- footer cut-off -------------------------------------------
        $footY = INF;
        foreach ($words as $w) {
            if (preg_match('/^(Important|Authorised|Registered|Financial)$/i', $w['t']) && $w['lx'] < $pageW * 0.35
                && ($hdrY === null || $w['cy'] > $hdrY + 8 * $tol)) {
                $footY = min($footY, $w['cy'] - $tol * 0.8);
            }
        }

        // --- keep table words ----------------------------------------
        $keep = [];
        foreach ($words as $w) {
            if ($hdrY !== null && $w['cy'] < $hdrY + $tol * 1.2) {
                continue;
            }
            if ($w['cy'] >= $footY || $w['lx'] < $dateLeft - 120) {
                continue;
            }
            $keep[] = $w;
        }

        // --- classify words -------------------------------------------
        $anchors = ['w' => $aw, 'p' => $ap, 'b' => $ab];
        $dates = [];
        foreach ($keep as $k => $w) {
            $keep[$k]['kind'] = 'text';
            $d = self::asDate($w['t']);
            if ($d !== null && abs($w['lx'] - $dateLeft) < 150) {
                $keep[$k]['kind'] = 'date';
                $keep[$k]['val'] = $d;
                $dates[] = $k;
                continue;
            }
            $m = self::asMoney($w['t']);
            if ($m === null && $w['lx'] > $aw - 160) {
                $keep[$k]['kind'] = 'junk';
                continue;
            }
            if ($m !== null) {
                $best = null;
                $bestD = 85.0;
                foreach ($anchors as $col => $x) {
                    $dist = abs($w['rx'] - $x);
                    if ($dist <= $bestD) {
                        $bestD = $dist;
                        $best = $col;
                    }
                }
                if ($best !== null) {
                    $keep[$k]['kind'] = 'money';
                    $keep[$k]['col'] = $best;
                    $keep[$k]['val'] = $m;
                }
            }
        }

        usort($dates, fn ($a, $b) => $keep[$a]['cy'] <=> $keep[$b]['cy']);

        // --- blocks: every word belongs to the last date line above it -----
        $blocks = [];
        foreach ($dates as $bi => $k) {
            $blocks[$bi] = ['date' => $keep[$k]['val'], 'y' => $keep[$k]['cy'], 'words' => []];
        }
        if (!$blocks) {
            return 'Royal Bank of Scotland';
        }
        foreach ($keep as $k => $w) {
            if ($w['kind'] === 'date' || $w['kind'] === 'junk') {
                continue;
            }
            $bi = null;
            foreach ($blocks as $i => $b) {
                if ($b['y'] - $tol * 0.8 <= $w['cy']) {
                    $bi = $i;
                } else {
                    break;
                }
            }
            if ($bi !== null) {
                $blocks[$bi]['words'][] = $w;
            }
        }

        $out = ['Royal Bank of Scotland'];
        foreach ($blocks as $b) {
            foreach (self::blockToRows($b, $tol) as $line) {
                $out[] = $line;
            }
        }
        return implode("\n", $out);
    }

    /** @return array<int,string> */
    private static function blockToRows(array $block, float $tol): array
    {
        $words = $block['words'];
        usort($words, fn ($a, $b) => $a['cy'] <=> $b['cy']);

        // visual lines
        $lines = [];
        $cur = [];
        $anchor = null;
        foreach ($words as $w) {
            if ($anchor !== null && abs($w['cy'] - $anchor) > $tol) {
                $lines[] = $cur;
                $cur = [];
                $anchor = null;
            }
            $cur[] = $w;
            $anchor = $anchor === null ? $w['cy'] : ($anchor * (count($cur) - 1) + $w['cy']) / count($cur);
        }
        if ($cur) {
            $lines[] = $cur;
        }

        $rows = [];
        $desc = [];
        $money = ['w' => null, 'p' => null, 'b' => null];
        $last = null;
        $seenMoney = false;

        $emit = function () use (&$rows, &$desc, &$money, &$last, $block) {
            $d = trim(preg_replace('/\s+/u', ' ', implode(' ', $desc)) ?? '');
            $d = self::cleanDesc($d);
            $rows[] = 'RBS|' . $block['date'] . '|' . str_replace('|', ' ', $d) . '|' . ($money['w'] ?? '') . '|' . ($money['p'] ?? '') . '|' . ($money['b'] ?? '');
            $last = count($rows) - 1;
            $desc = [];
            $money = ['w' => null, 'p' => null, 'b' => null];
        };

        foreach ($lines as $line) {
            usort($line, fn ($a, $b) => $a['lx'] <=> $b['lx']);
            $hasBalance = false;
            foreach ($line as $w) {
                if ($w['kind'] === 'money') {
                    $money[$w['col']] = $w['val'];
                    $seenMoney = true;
                    if ($w['col'] === 'b') {
                        $hasBalance = true;
                    }
                } elseif (!preg_match('/^[^\w&\/-]+$/u', $w['t'])) {
                    $desc[] = $w['t'];
                }
            }
            if ($hasBalance) {
                $emit();
            }
        }

        if ($desc || $money['w'] !== null || $money['p'] !== null) {
            if ($money['w'] !== null || $money['p'] !== null) {
                // amount without a balance: the balance chain fills it in
                $emit();
            } elseif ($last !== null) {
                // trailing text after the balance line belongs to that row
                $rows[$last] = self::appendDesc($rows[$last], implode(' ', $desc));
            } else {
                // header of a row that continues at the top of the next page
                $rows[] = 'RBS-FRAG|' . $block['date'] . '|' . str_replace('|', ' ', trim(implode(' ', $desc)));
            }
        }

        return $rows;
    }

    private static function cleanDesc(string $d): string
    {
        $d = str_replace('§', '5', $d);
        return preg_replace('/(?<![A-Za-z0-9])[^\sA-Za-z0-9]{0,3}[lLiIjJ1|]{0,2}[^\sA-Za-z0-9]{0,3}[O0o][Ww][Uu]{1,2}(?![A-Za-z0-9])/u', 'IOWU', $d) ?? $d;
    }

    private static function appendDesc(string $row, string $extra): string
    {
        $f = explode('|', $row, 6);
        $f[2] = trim($f[2] . ' ' . str_replace('|', ' ', $extra));
        return implode('|', $f);
    }

    /** "05/04/2024" (with OCR O/l/I confusions) -> same string, or null. */
    private static function asDate(string $t): ?string
    {
        $t = trim($t, " \t|_.,;:");
        if (!preg_match('#^[\dOolI]{2}/[\dOolI]{2}/[\dOolI]{4}$#', $t)) {
            return null;
        }
        $t = strtr($t, ['O' => '0', 'o' => '0', 'l' => '1', 'I' => '1']);
        return preg_match('#^\d{2}/\d{2}/\d{4}$#', $t) ? $t : null;
    }

    /** Money token (with OCR confusions repaired) -> "1234.56" without commas, or null. */
    private static function asMoney(string $t): ?string
    {
        $t = trim($t, " \t|_;:'\"`");
        $t = rtrim($t, '.,');
        if ($t === '' || !preg_match('/\d/', $t)) {
            return null;
        }
        // Tesseract reads a 5 as "§" / "S" and the decimal point as ":" or ";" in this typeface.
        $t = strtr($t, ['§' => '5', '$' => '5', 'S' => '5', 's' => '5', ':' => '.', ';' => '.']);
        if (!preg_match('/^-?[\dOolI|,]*\d[\dOolI|,]*[.,][\dOolI]{2}$/', $t)) {
            return null;
        }
        $t = strtr($t, ['O' => '0', 'o' => '0', 'l' => '1', 'I' => '1', '|' => '1']);
        if (preg_match('/^(-?\d+),(\d{2})$/', $t, $m)) {
            $t = $m[1] . '.' . $m[2];
        }
        $t = str_replace(',', '', $t);
        return preg_match('/^-?\d+\.\d{2}$/', $t) ? $t : null;
    }
}
