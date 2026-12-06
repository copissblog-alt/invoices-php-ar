<?php
declare(strict_types=1);

// اختبارات بلا PHPUnit: php tests/run.php
define('APP_ROOT', dirname(__DIR__));
define('APP_DATA', sys_get_temp_dir());
putenv('APP_DB=' . ($dbFile = tempnam(sys_get_temp_dir(), 'invtest')));
unlink($dbFile);
require APP_ROOT . '/src/money.php';
require APP_ROOT . '/src/core.php';
require APP_ROOT . '/src/invoices.php';

$pass = $fail = 0;
function check(string $name, $got, $want): void
{
    global $pass, $fail;
    if ($got === $want) {
        $pass++;
        return;
    }
    $fail++;
    echo "✗ $name\n  المتوقع: " . var_export($want, true) . "\n  الناتج:  " . var_export($got, true) . "\n";
}
function throws(string $name, callable $fn, string $needle = ''): void
{
    try {
        $fn();
        check($name, 'لم يرمِ استثناء', 'استثناء');
    } catch (Throwable $e) {
        check($name, $needle === '' || str_contains($e->getMessage(), $needle), true);
    }
}

// ---- التفقيط ----
$cases = [
    123550 => 'فقط ألف ومئتان وخمسة وثلاثون ريالاً سعودياً وخمسون هللة لا غير',
    100 => 'فقط ريال سعودي واحد لا غير',
    200 => 'فقط ريالان سعوديان لا غير',
    300 => 'فقط ثلاثة ريالات سعودية لا غير',
    1100 => 'فقط أحد عشر ريالاً سعودياً لا غير',
    10000 => 'فقط مئة ريال سعودي لا غير',
    1 => 'فقط هللة واحدة لا غير',
    21 => 'فقط إحدى وعشرون هللة لا غير',
    305 => 'فقط ثلاثة ريالات سعودية وخمس هللات لا غير',
    1100000 => 'فقط أحد عشر ألف ريال سعودي لا غير',
    300000000 => 'فقط ثلاثة ملايين ريال سعودي لا غير',
    100000000 => 'فقط مليون ريال سعودي لا غير',
    0 => 'فقط صفر ريال سعودي لا غير',
];
foreach ($cases as $n => $want) {
    check("tafqeet $n", tafqeet($n), $want);
}
check('tafqeet KWD', tafqeet(1234567, 'KWD'), 'فقط ألف ومئتان وأربعة وثلاثون ديناراً كويتياً وخمسمئة وسبعة وستون فلساً لا غير');
check('ar_words 2000', ar_words(2000), 'ألفان');
check('ar_words 1002003', ar_words(1002003), 'مليون وألفان وثلاثة');
check('ar_words 12 fem', ar_words(12, true), 'اثنتا عشرة');

// ---- المبالغ ----
check('parse 1,234.5', parse_money('1,234.5'), 123450);
check('parse arabic digits', parse_money('١٢٣٤٫٥'), 123450);
check('parse 0.07', parse_money('0.07'), 7);
check('parse KWD', parse_money('1.234', 'KWD'), 1234);
throws('reject 3 decimals SAR', fn () => parse_money('1.234'), 'غير صالح');
throws('reject 1e5', fn () => parse_money('1e5'));
throws('reject empty', fn () => parse_money(''));
check('qty 7.5', parse_qty('7.5'), 7500);
throws('qty zero', fn () => parse_qty('0'));
check('div_round half up', [div_round(5, 10), div_round(4, 10), div_round(-5, 10), div_round(15, 10)], [1, 0, -1, 2]);
check('line 1.5 × 33.33', line_total(1500, 3333), 5000);
$t = totals([['qty' => 1000, 'price' => 450000], ['qty' => 12000, 'price' => 8999], ['qty' => 7500, 'price' => 15000]], 25000, 1500);
check('totals', $t, ['subtotal' => 670488, 'discount' => 25000, 'taxable' => 645488, 'vat' => 96823, 'total' => 742311]);
check('discount capped', totals([['qty' => 1000, 'price' => 100]], 999, 1500)['discount'], 100);
check('fmt', fmt_money(742311), '7,423.11 ر.س');
check('fmt negative', fmt_money(-5), '-0.05 ر.س');
check('ar_count', [ar_count(1, 'فاتورة', 'فاتورتين', 'فواتير'), ar_count(2, 'فاتورة', 'فاتورتين', 'فواتير'), ar_count(5, 'فاتورة', 'فاتورتين', 'فواتير'), ar_count(25, 'فاتورة', 'فاتورتين', 'فواتير')],
    ['فاتورة واحدة', 'فاتورتين', '5 فواتير', '25 فاتورة']);

// ---- TLV ----
$b = zatca_tlv('مؤسسة قيد', '300000000000003', '2026-12-04T17:10:17Z', '7423.11', '968.23');
check('tlv roundtrip', tlv_decode($b), [1 => 'مؤسسة قيد', 2 => '300000000000003', 3 => '2026-12-04T17:10:17Z', 4 => '7423.11', 5 => '968.23']);
check('tlv length is bytes', ord(base64_decode($b)[1]), strlen('مؤسسة قيد'));
throws('tlv too long', fn () => zatca_tlv(str_repeat('أ', 200), '3', 't', '1', '1'), '255');
check('vat number', [valid_vat_number('300000000000003'), valid_vat_number('123'), valid_vat_number('')], [true, false, true]);

// ---- الفواتير ----
q("INSERT INTO clients (name) VALUES ('عميل')");
$post = ['client_id' => '1', 'issue_date' => '2026-12-01', 'due_date' => '2026-12-15', 'currency' => 'SAR', 'vat' => '15',
    'desc' => ['تصميم', '', 'دعم'], 'qty' => ['1', '', '2'], 'price' => ['1000', '', '250.5'], 'discount' => ''];
[$f, $lines] = invoice_from_post($post);
check('empty row skipped', count($lines), 2);
check('form totals', [$f['subtotal'], $f['vat'], $f['total']], [150100, 22515, 172615]);
throws('no lines', fn () => invoice_from_post(['desc' => [''], 'qty' => [''], 'price' => ['']] + $post), 'بنداً');
throws('bad date', fn () => invoice_from_post(['issue_date' => '2026-02-30'] + $post), 'الإصدار');
throws('due before issue', fn () => invoice_from_post(['due_date' => '2026-11-01'] + $post), 'الاستحقاق قبل');
throws('bad line names line', fn () => invoice_from_post(['price' => ['abc', '', '1']] + $post), 'البند 1');
throws('unknown client', fn () => invoice_from_post(['client_id' => '99'] + $post), 'عميلاً');

$a = save_invoice(null, $f, $lines);
$d = save_invoice(null, $f, $lines);
q('DELETE FROM invoices WHERE id = ?', [$d]); // مسودة محذوفة لا تترك فجوة
$c = save_invoice(null, $f, $lines);
check('numbers sequential', [issue_invoice($a), issue_invoice($c)], ['INV-2026-0001', 'INV-2026-0002']);
throws('issue twice', fn () => issue_invoice($a), 'ليست مسودة');
throws('edit issued', fn () => save_invoice($a, $f, $lines), 'المسودات');

check('state due', invoice($a)['state'], invoice($a)['due_date'] < date('Y-m-d') ? 'overdue' : 'due');
add_payment($a, '1000', '2026-12-05', 'تحويل', '');
check('state partial/overdue', in_array(invoice($a)['state'], ['partial', 'overdue'], true), true);
throws('overpay', fn () => add_payment($a, '9999', '2026-12-05', '', ''), 'أكبر من المتبقي');
throws('zero pay', fn () => add_payment($a, '0', '2026-12-05', '', ''), 'أكبر من صفر');
add_payment($a, '726.15', '2026-12-06', '', '');
check('state paid', invoice($a)['state'], 'paid');
check('overdue calc', invoice_state(['status' => 'issued', 'balance' => 10, 'paid' => 0, 'due_date' => '2026-01-01'], '2026-02-01'), 'overdue');

// ---- ترقيم متزامن: عمليتان تصدران 40 فاتورة معاً ----
$script = sys_get_temp_dir() . '/inv_issue_' . getmypid() . '.php';
file_put_contents($script, '<?php define("APP_ROOT", ' . var_export(APP_ROOT, true) . '); define("APP_DATA", sys_get_temp_dir());
require APP_ROOT . "/src/money.php"; require APP_ROOT . "/src/core.php"; require APP_ROOT . "/src/invoices.php";
foreach (json_decode($argv[1]) as $id) { issue_invoice($id); usleep(200); }');
$ids = [];
for ($i = 0; $i < 40; $i++) {
    $ids[] = save_invoice(null, $f, $lines);
}
$procs = [];
foreach (array_chunk($ids, 20) as $chunk) {
    $procs[] = proc_open([PHP_BINARY, $script, json_encode($chunk)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['APP_DB' => getenv('APP_DB')]);
}
foreach ($procs as $p) {
    proc_close($p);
}
unlink($script);
$nums = array_column(q("SELECT number FROM invoices WHERE number IS NOT NULL ORDER BY number")->fetchAll(), 'number');
$expect = array_map(fn ($n) => 'INV-2026-' . str_pad((string) $n, 4, '0', STR_PAD_LEFT), range(1, 42));
check('concurrent numbering unique & gapless', $nums, $expect);

@unlink(getenv('APP_DB'));
@unlink(getenv('APP_DB') . '-wal');
@unlink(getenv('APP_DB') . '-shm');
echo "\n$pass ناجح، $fail فاشل\n";
exit($fail ? 1 : 0);
