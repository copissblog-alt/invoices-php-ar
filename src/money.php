<?php
declare(strict_types=1);

/*
 * المبالغ أعداد صحيحة بأصغر وحدة (هللة، فلس، سنت). لا float أبداً:
 * 0.1 + 0.2 في float لا تساوي 0.3، وأخطاء التقريب تظهر في مجاميع الفواتير.
 */

const CURRENCIES = [
    // الرمز => [الكسور في الوحدة، المفرد، المثنى، الجمع، التمييز، مؤنث؟، الكسر: مفرد، مثنى، جمع، تمييز، مؤنث؟، الرمز المختصر]
    'SAR' => [100, 'ريال سعودي', 'ريالان سعوديان', 'ريالات سعودية', 'ريالاً سعودياً', false, 'هللة', 'هللتان', 'هللات', 'هللة', true, 'ر.س'],
    'AED' => [100, 'درهم إماراتي', 'درهمان إماراتيان', 'دراهم إماراتية', 'درهماً إماراتياً', false, 'فلس', 'فلسان', 'فلوس', 'فلساً', false, 'د.إ'],
    'QAR' => [100, 'ريال قطري', 'ريالان قطريان', 'ريالات قطرية', 'ريالاً قطرياً', false, 'درهم', 'درهمان', 'دراهم', 'درهماً', false, 'ر.ق'],
    'KWD' => [1000, 'دينار كويتي', 'ديناران كويتيان', 'دنانير كويتية', 'ديناراً كويتياً', false, 'فلس', 'فلسان', 'فلوس', 'فلساً', false, 'د.ك'],
    'EGP' => [100, 'جنيه مصري', 'جنيهان مصريان', 'جنيهات مصرية', 'جنيهاً مصرياً', false, 'قرش', 'قرشان', 'قروش', 'قرشاً', false, 'ج.م'],
    'USD' => [100, 'دولار أمريكي', 'دولاران أمريكيان', 'دولارات أمريكية', 'دولاراً أمريكياً', false, 'سنت', 'سنتان', 'سنتات', 'سنتاً', false, '$'],
];

function currency(string $code): array
{
    if (!isset(CURRENCIES[$code])) {
        throw new InvalidArgumentException("عملة غير مدعومة: $code");
    }
    return CURRENCIES[$code];
}

function minor_digits(string $code): int
{
    return (int) round(log10(currency($code)[0]));
}

/** "1,234.5" أو "١٢٣٤٫٥" -> 123450 هللة. يرفض الصيغ الغامضة بدل تخمينها. */
function parse_money(string $s, string $code = 'SAR'): int
{
    $s = strtr(trim($s), ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', '٬' => ',', '،' => ',']);
    $s = str_replace([',', ' '], '', $s);
    $d = minor_digits($code);
    if (!preg_match('/^(-?)(\d{1,12})(?:\.(\d{1,' . $d . '}))?$/', $s, $m)) {
        throw new InvalidArgumentException('مبلغ غير صالح');
    }
    $frac = str_pad($m[3] ?? '', $d, '0');
    $v = (int) $m[2] * (10 ** $d) + (int) $frac;
    return $m[1] === '-' ? -$v : $v;
}

/** الكمية بالألف: "1.5" -> 1500 */
function parse_qty(string $s): int
{
    $s = strtr(trim($s), ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.']);
    if (!preg_match('/^(\d{1,7})(?:\.(\d{1,3}))?$/', $s, $m) || ($m[1] === '0' && trim($m[2] ?? '', '0') === '')) {
        throw new InvalidArgumentException('كمية غير صالحة');
    }
    return (int) $m[1] * 1000 + (int) str_pad($m[2] ?? '', 3, '0');
}

/** قسمة صحيحة بتقريب النصف بعيداً عن الصفر */
function div_round(int $a, int $b): int
{
    $q = intdiv($a, $b);
    $r = $a % $b;
    if (abs($r) * 2 >= abs($b)) {
        $q += ($a >= 0) === ($b > 0) ? 1 : -1;
    }
    return $q;
}

function line_total(int $qtyMilli, int $unitMinor): int
{
    return div_round($qtyMilli * $unitMinor, 1000);
}

/**
 * مجاميع الفاتورة. الضريبة تُحسب مرة واحدة على المجموع بعد الخصم، لا على كل سطر،
 * فلا يتراكم فرق التقريب. $rateBp بالنقاط الأساسية: 1500 = 15%.
 */
function totals(array $lines, int $discount, int $rateBp): array
{
    $sub = 0;
    foreach ($lines as $l) {
        $sub += line_total($l['qty'], $l['price']);
    }
    $discount = max(0, min($discount, $sub));
    $taxable = $sub - $discount;
    $vat = div_round($taxable * $rateBp, 10000);
    return ['subtotal' => $sub, 'discount' => $discount, 'taxable' => $taxable, 'vat' => $vat, 'total' => $taxable + $vat];
}

function fmt_money(int $minor, string $code = 'SAR', bool $symbol = true): string
{
    $f = currency($code)[0];
    $d = minor_digits($code);
    $sign = $minor < 0 ? '-' : '';
    $minor = abs($minor);
    $s = $sign . number_format(intdiv($minor, $f)) . '.' . str_pad((string) ($minor % $f), $d, '0', STR_PAD_LEFT);
    return $symbol ? $s . ' ' . currency($code)[11] : $s;
}

function fmt_qty(int $milli): string
{
    $s = intdiv($milli, 1000) . ($milli % 1000 ? '.' . rtrim(str_pad((string) ($milli % 1000), 3, '0', STR_PAD_LEFT), '0') : '');
    return $s;
}

// ---------------- التفقيط ----------------

/** العدد كتابةً: 1235 -> «ألف ومئتان وخمسة وثلاثون». $fem للمعدود المؤنث (هللة). */
function ar_words(int $n, bool $fem = false, bool $noun_follows = false): string
{
    if ($n === 0) {
        return 'صفر';
    }
    $scales = [
        [1_000_000_000, 'مليار', 'ملياران', 'مليارات', 'ملياراً'],
        [1_000_000, 'مليون', 'مليونان', 'ملايين', 'مليوناً'],
        [1_000, 'ألف', 'ألفان', 'آلاف', 'ألفاً'],
    ];
    $parts = [];
    foreach ($scales as [$size, $one, $two, $few, $many]) {
        $k = intdiv($n, $size);
        $n %= $size;
        if ($k === 0) {
            continue;
        }
        $r = $k % 100;
        if ($k === 1) {
            $parts[] = $one;
        } elseif ($k === 2) {
            $parts[] = $two;
        } elseif ($r >= 3 && $r <= 10) {
            $parts[] = under_1000($k, false) . ' ' . $few;
        } elseif ($r >= 11) {
            // «أحد عشر ألفاً» وحدها، لكن «أحد عشر ألف ريال» إن تبعها المعدود
            $parts[] = under_1000($k, false) . ' ' . ($noun_follows && $n === 0 ? $one : $many);
        } else {
            $parts[] = under_1000($k, false) . ' ' . $one; // 100، 200، 300 ألف
        }
    }
    if ($n > 0) {
        $parts[] = under_1000($n, $fem);
    }
    return implode(' و', $parts);
}

function under_1000(int $n, bool $fem): string
{
    $hundreds = ['', 'مئة', 'مئتان', 'ثلاثمئة', 'أربعمئة', 'خمسمئة', 'ستمئة', 'سبعمئة', 'ثمانمئة', 'تسعمئة'];
    $parts = [];
    if ($n >= 100) {
        $parts[] = $hundreds[intdiv($n, 100)];
        $n %= 100;
    }
    if ($n > 0) {
        $parts[] = under_100($n, $fem);
    }
    return implode(' و', $parts);
}

function under_100(int $n, bool $fem): string
{
    // المعدود المذكر: العدد 3-9 مؤنث اللفظ (ثلاثة ريالات)، والمؤنث بالعكس (ثلاث هللات)
    $m = ['', 'واحد', 'اثنان', 'ثلاثة', 'أربعة', 'خمسة', 'ستة', 'سبعة', 'ثمانية', 'تسعة', 'عشرة'];
    $f = ['', 'واحدة', 'اثنتان', 'ثلاث', 'أربع', 'خمس', 'ست', 'سبع', 'ثماني', 'تسع', 'عشر'];
    $u = $fem ? $f : $m;
    $tens = ['', '', 'عشرون', 'ثلاثون', 'أربعون', 'خمسون', 'ستون', 'سبعون', 'ثمانون', 'تسعون'];
    if ($n <= 10) {
        return $u[$n];
    }
    if ($n < 20) {
        if ($n === 11) {
            return $fem ? 'إحدى عشرة' : 'أحد عشر';
        }
        if ($n === 12) {
            return $fem ? 'اثنتا عشرة' : 'اثنا عشر';
        }
        return $u[$n - 10] . ($fem ? ' عشرة' : ' عشر');
    }
    $one = $n % 10;
    if ($one === 1 && $fem) {
        return 'إحدى و' . $tens[intdiv($n, 10)];
    }
    return $one ? $u[$one] . ' و' . $tens[intdiv($n, 10)] : $tens[intdiv($n, 10)];
}

/** اسم المعدود حسب العدد: 1 ريال، 2 ريالان، 3-10 ريالات، 11-99 ريالاً، المئات ريال */
function counted(int $n, string $one, string $two, string $few, string $many): string
{
    $r = $n % 100;
    if ($n === 2) {
        return $two;
    }
    if ($r >= 3 && $r <= 10) {
        return $few;
    }
    if ($r >= 11) {
        return $many;
    }
    return $one;
}

/** «فقط ألف ومئتان وخمسة وثلاثون ريالاً سعودياً وخمسون هللة لا غير» */
function tafqeet(int $minor, string $code = 'SAR'): string
{
    [$f, $one, $two, $few, $many, $fem, $s1, $s2, $s3, $s4, $sfem] = currency($code);
    $whole = intdiv(abs($minor), $f);
    $frac = abs($minor) % $f;
    $phrase = function (int $n, string $one, string $two, string $few, string $many, bool $fem): string {
        if ($n === 1) {
            return $one . ' ' . ($fem ? 'واحدة' : 'واحد');
        }
        if ($n === 2) {
            return $two;
        }
        return ar_words($n, $fem, true) . ' ' . counted($n, $one, $two, $few, $many);
    };
    $out = [];
    if ($whole > 0 || $frac === 0) {
        $out[] = $whole === 0 ? 'صفر ' . $one : $phrase($whole, $one, $two, $few, $many, $fem);
    }
    if ($frac > 0) {
        $out[] = $phrase($frac, $s1, $s2, $s3, $s4, $sfem);
    }
    return 'فقط ' . implode(' و', $out) . ' لا غير';
}

/** «في فاتورة واحدة» «في فاتورتين» «في 3 فواتير» «في 11 فاتورة» — للعدد بعد حرف جر */
function ar_count(int $n, string $one, string $two, string $few, bool $fem = true): string
{
    $r = $n % 100;
    return match (true) {
        $n === 0 => '0 ' . $few,
        $n === 1 => $one . ($fem ? ' واحدة' : ' واحد'),
        $n === 2 => $two,
        $r >= 3 && $r <= 10 => $n . ' ' . $few,
        default => $n . ' ' . $one,
    };
}
