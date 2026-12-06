<?php
declare(strict_types=1);

const SCHEMA = <<<'SQL'
CREATE TABLE IF NOT EXISTS users (
  id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE COLLATE NOCASE, name TEXT NOT NULL, password TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS login_attempts (ip TEXT NOT NULL, at INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS clients (
  id INTEGER PRIMARY KEY, name TEXT NOT NULL, vat_number TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '',
  phone TEXT NOT NULL DEFAULT '', address TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS invoices (
  id INTEGER PRIMARY KEY,
  number TEXT UNIQUE,                         -- يُعطى عند الإصدار فقط، فلا فجوات في الترقيم بسبب المسودات المحذوفة
  client_id INTEGER NOT NULL REFERENCES clients(id),
  status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','issued','void')),
  issue_date TEXT NOT NULL, due_date TEXT NOT NULL, issued_at TEXT,
  currency TEXT NOT NULL, vat_bp INTEGER NOT NULL, discount INTEGER NOT NULL DEFAULT 0,
  subtotal INTEGER NOT NULL DEFAULT 0, vat INTEGER NOT NULL DEFAULT 0, total INTEGER NOT NULL DEFAULT 0,
  notes TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS items (
  id INTEGER PRIMARY KEY, invoice_id INTEGER NOT NULL REFERENCES invoices(id) ON DELETE CASCADE,
  pos INTEGER NOT NULL, description TEXT NOT NULL, qty INTEGER NOT NULL, price INTEGER NOT NULL, amount INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS payments (
  id INTEGER PRIMARY KEY, invoice_id INTEGER NOT NULL REFERENCES invoices(id), amount INTEGER NOT NULL CHECK (amount > 0),
  paid_on TEXT NOT NULL, method TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE INDEX IF NOT EXISTS invoices_client ON invoices(client_id);
CREATE INDEX IF NOT EXISTS payments_invoice ON payments(invoice_id);
SQL;

const DEFAULTS = [
    'business_name' => 'مؤسستي', 'vat_number' => '', 'address' => '', 'phone' => '', 'email' => '',
    'currency' => 'SAR', 'vat_bp' => '1500', 'prefix' => 'INV-', 'due_days' => '14', 'footer' => 'شكراً لتعاملكم معنا.',
];

function setting(string $k): string
{
    static $cache = null;
    if ($cache === null) {
        $cache = DEFAULTS;
        foreach (q('SELECT k, v FROM settings')->fetchAll() as $r) {
            $cache[$r['k']] = $r['v'];
        }
    }
    return $cache[$k] ?? '';
}

function valid_date(string $d): bool
{
    $t = DateTime::createFromFormat('!Y-m-d', $d);
    return $t !== false && $t->format('Y-m-d') === $d;
}

/** رقم ضريبي سعودي: 15 رقماً يبدأ وينتهي بـ 3 */
function valid_vat_number(string $v): bool
{
    return $v === '' || (bool) preg_match('/^3\d{13}3$/', $v);
}

// ---------------- رمز QR للفاتورة المبسطة (TLV) ----------------

/**
 * TLV كما في متطلبات هيئة الزكاة والضريبة والجمارك للفاتورة المبسطة:
 * 1 اسم البائع، 2 الرقم الضريبي، 3 وقت الإصدار، 4 الإجمالي مع الضريبة، 5 الضريبة. ثم Base64.
 */
function zatca_tlv(string $seller, string $vatNo, string $isoTime, string $total, string $vat): string
{
    $out = '';
    foreach ([1 => $seller, 2 => $vatNo, 3 => $isoTime, 4 => $total, 5 => $vat] as $tag => $val) {
        if (strlen($val) > 255) {
            throw new LengthException("الحقل $tag أطول من 255 بايت");
        }
        $out .= chr($tag) . chr(strlen($val)) . $val;
    }
    return base64_encode($out);
}

function tlv_decode(string $b64): array
{
    $raw = base64_decode($b64, true);
    $out = [];
    for ($i = 0; $raw !== false && $i + 2 <= strlen($raw);) {
        $tag = ord($raw[$i]);
        $len = ord($raw[$i + 1]);
        $out[$tag] = substr($raw, $i + 2, $len);
        $i += 2 + $len;
    }
    return $out;
}

function invoice_qr(array $inv): string
{
    $dec = minor_digits($inv['currency']);
    $num = fn (int $m) => fmt_money($m, $inv['currency'], false);
    $time = (new DateTime($inv['issued_at'] ?? 'now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    return zatca_tlv(setting('business_name'), setting('vat_number'), $time, str_replace(',', '', $num((int) $inv['total'])), str_replace(',', '', $num((int) $inv['vat'])));
}

// ---------------- الفواتير ----------------

function invoice(int $id): ?array
{
    $inv = one('SELECT i.*, c.name client_name, c.vat_number client_vat, c.address client_address, c.email client_email, c.phone client_phone
                FROM invoices i JOIN clients c ON c.id = i.client_id WHERE i.id = ?', [$id]);
    if (!$inv) {
        return null;
    }
    $inv['items'] = q('SELECT * FROM items WHERE invoice_id = ? ORDER BY pos', [$id])->fetchAll();
    $inv['payments'] = q('SELECT * FROM payments WHERE invoice_id = ? ORDER BY paid_on, id', [$id])->fetchAll();
    $inv['paid'] = array_sum(array_column($inv['payments'], 'amount'));
    $inv['balance'] = (int) $inv['total'] - $inv['paid'];
    $inv['state'] = invoice_state($inv);
    return $inv;
}

/** الحالة المعروضة: مسودة، ملغاة، مدفوعة، مدفوعة جزئياً، متأخرة، مستحقة */
function invoice_state(array $inv, ?string $today = null): string
{
    $today ??= date('Y-m-d');
    if ($inv['status'] !== 'issued') {
        return $inv['status'];
    }
    if ($inv['balance'] <= 0) {
        return 'paid';
    }
    if ($inv['due_date'] < $today) {
        return 'overdue';
    }
    return $inv['paid'] > 0 ? 'partial' : 'due';
}

const STATE_LABEL = ['draft' => 'مسودة', 'void' => 'ملغاة', 'paid' => 'مدفوعة', 'partial' => 'مدفوعة جزئياً', 'overdue' => 'متأخرة', 'due' => 'مستحقة'];

/**
 * يقرأ نموذج الفاتورة ويتحقق منه ويعيد [الحقول، البنود] أو يرمي InvalidArgumentException برسالة عربية.
 */
function invoice_from_post(array $p): array
{
    $cur = $p['currency'] ?? setting('currency');
    currency($cur);
    $client = (int) ($p['client_id'] ?? 0);
    if (!one('SELECT id FROM clients WHERE id = ?', [$client])) {
        throw new InvalidArgumentException('اختر عميلاً');
    }
    foreach (['issue_date' => 'تاريخ الإصدار', 'due_date' => 'تاريخ الاستحقاق'] as $k => $label) {
        if (!valid_date((string) ($p[$k] ?? ''))) {
            throw new InvalidArgumentException("$label غير صالح");
        }
    }
    if ($p['due_date'] < $p['issue_date']) {
        throw new InvalidArgumentException('الاستحقاق قبل الإصدار');
    }
    $vat = (string) ($p['vat'] ?? '15');
    if (!preg_match('/^\d{1,2}(\.\d{1,2})?$/', $vat)) {
        throw new InvalidArgumentException('نسبة الضريبة غير صالحة');
    }
    $vatBp = (int) round((float) $vat * 100);
    $lines = [];
    $desc = $p['desc'] ?? [];
    foreach ((array) $desc as $i => $d) {
        $d = trim((string) $d);
        $qty = trim((string) ($p['qty'][$i] ?? ''));
        $price = trim((string) ($p['price'][$i] ?? ''));
        if ($d === '' && $qty === '' && $price === '') {
            continue; // سطر فارغ
        }
        $n = count($lines) + 1;
        if ($d === '' || mb_strlen($d) > 300) {
            throw new InvalidArgumentException("البند $n: الوصف مطلوب (حتى 300 حرف)");
        }
        try {
            $lines[] = ['description' => $d, 'qty' => parse_qty($qty), 'price' => parse_money($price, $cur)];
        } catch (InvalidArgumentException $ex) {
            throw new InvalidArgumentException("البند $n: " . $ex->getMessage());
        }
        if (end($lines)['price'] < 0) {
            throw new InvalidArgumentException("البند $n: السعر سالب. استعمل الخصم");
        }
    }
    if (!$lines) {
        throw new InvalidArgumentException('أضف بنداً واحداً على الأقل');
    }
    if (count($lines) > 200) {
        throw new InvalidArgumentException('200 بند كحد أقصى');
    }
    $discount = ($p['discount'] ?? '') === '' ? 0 : parse_money((string) $p['discount'], $cur);
    if ($discount < 0) {
        throw new InvalidArgumentException('الخصم سالب');
    }
    $t = totals($lines, $discount, $vatBp);
    $fields = [
        'client_id' => $client, 'issue_date' => $p['issue_date'], 'due_date' => $p['due_date'], 'currency' => $cur,
        'vat_bp' => $vatBp, 'discount' => $t['discount'], 'subtotal' => $t['subtotal'], 'vat' => $t['vat'], 'total' => $t['total'],
        'notes' => mb_substr(trim((string) ($p['notes'] ?? '')), 0, 2000),
    ];
    return [$fields, $lines];
}

function save_invoice(?int $id, array $fields, array $lines): int
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if ($id) {
            $cur = one('SELECT status FROM invoices WHERE id = ?', [$id]);
            if (!$cur || $cur['status'] !== 'draft') {
                throw new InvalidArgumentException('لا تُعدَّل إلا المسودات. الفاتورة الصادرة تُلغى ويُصدر غيرها');
            }
            $set = implode(', ', array_map(fn ($k) => "$k = ?", array_keys($fields)));
            q("UPDATE invoices SET $set WHERE id = ?", [...array_values($fields), $id]);
            q('DELETE FROM items WHERE invoice_id = ?', [$id]);
        } else {
            $cols = implode(', ', array_keys($fields));
            $qs = implode(', ', array_fill(0, count($fields), '?'));
            q("INSERT INTO invoices ($cols) VALUES ($qs)", array_values($fields));
            $id = (int) $pdo->lastInsertId();
        }
        foreach ($lines as $i => $l) {
            q('INSERT INTO items (invoice_id, pos, description, qty, price, amount) VALUES (?, ?, ?, ?, ?, ?)',
                [$id, $i + 1, $l['description'], $l['qty'], $l['price'], line_total($l['qty'], $l['price'])]);
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
}

/** الإصدار يعطي الرقم التالي داخل معاملة واحدة، فلا يتكرر رقم حتى مع طلبين متزامنين */
function issue_invoice(int $id): string
{
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $inv = one('SELECT status, issue_date FROM invoices WHERE id = ?', [$id]);
        if (!$inv || $inv['status'] !== 'draft') {
            throw new InvalidArgumentException('الفاتورة ليست مسودة');
        }
        $year = substr($inv['issue_date'], 0, 4);
        $prefix = setting('prefix') . $year . '-';
        $last = one('SELECT number FROM invoices WHERE number LIKE ? ORDER BY length(number) DESC, number DESC LIMIT 1', [$prefix . '%']);
        $next = $last ? (int) substr($last['number'], strlen($prefix)) + 1 : 1;
        $number = $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
        q("UPDATE invoices SET status = 'issued', number = ?, issued_at = ? WHERE id = ?", [$number, gmdate('Y-m-d H:i:s'), $id]);
        $pdo->exec('COMMIT');
        return $number;
    } catch (Throwable $ex) {
        $pdo->exec('ROLLBACK');
        throw $ex;
    }
}

function add_payment(int $invoiceId, string $amount, string $date, string $method, string $note): void
{
    $inv = invoice($invoiceId);
    if (!$inv || $inv['status'] !== 'issued') {
        throw new InvalidArgumentException('الدفعات للفواتير الصادرة فقط');
    }
    $m = parse_money($amount, $inv['currency']);
    if ($m <= 0) {
        throw new InvalidArgumentException('المبلغ يجب أن يكون أكبر من صفر');
    }
    if ($m > $inv['balance']) {
        throw new InvalidArgumentException('المبلغ أكبر من المتبقي (' . fmt_money($inv['balance'], $inv['currency']) . ')');
    }
    if (!valid_date($date)) {
        throw new InvalidArgumentException('تاريخ الدفع غير صالح');
    }
    q('INSERT INTO payments (invoice_id, amount, paid_on, method, note) VALUES (?, ?, ?, ?, ?)',
        [$invoiceId, $m, $date, mb_substr($method, 0, 50), mb_substr($note, 0, 200)]);
}

function dashboard_numbers(?string $today = null): array
{
    $today ??= date('Y-m-d');
    $rows = q("SELECT i.id, i.total, i.due_date, i.currency, COALESCE(SUM(p.amount), 0) paid
               FROM invoices i LEFT JOIN payments p ON p.invoice_id = i.id
               WHERE i.status = 'issued' GROUP BY i.id")->fetchAll();
    $out = ['outstanding' => 0, 'overdue' => 0, 'overdue_count' => 0, 'open_count' => 0];
    foreach ($rows as $r) {
        $bal = (int) $r['total'] - (int) $r['paid'];
        if ($bal <= 0 || $r['currency'] !== setting('currency')) {
            continue;
        }
        $out['outstanding'] += $bal;
        $out['open_count']++;
        if ($r['due_date'] < $today) {
            $out['overdue'] += $bal;
            $out['overdue_count']++;
        }
    }
    $month = substr($today, 0, 7);
    $out['paid_month'] = (int) one("SELECT COALESCE(SUM(p.amount), 0) s FROM payments p JOIN invoices i ON i.id = p.invoice_id
                                    WHERE substr(p.paid_on, 1, 7) = ? AND i.currency = ?", [$month, setting('currency')])['s'];
    return $out;
}
