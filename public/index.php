<?php
declare(strict_types=1);

// الواجهة الوحيدة المكشوفة للويب. الكود والبيانات خارج public/.
define('APP_ROOT', dirname(__DIR__));
define('APP_DATA', getenv('APP_DATA') ?: APP_ROOT . '/data');
const APP_SESSION = 'inv_sess';

require APP_ROOT . '/src/money.php';
require APP_ROOT . '/src/core.php';
require APP_ROOT . '/src/invoices.php';
require APP_ROOT . '/src/views.php';

send_security_headers();
start_session();
check_csrf();

$r = (string) ($_GET['r'] ?? 'dashboard');
$id = (int) ($_GET['id'] ?? 0);
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$ip = $_SERVER['REMOTE_ADDR'] ?? '';

// أول تشغيل: لا مستخدمين بعد
if (!one('SELECT id FROM users LIMIT 1')) {
    $err = '';
    if ($isPost) {
        $email = post('email');
        $pass = (string) ($_POST['password'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $err = 'بريد غير صالح';
        } elseif (mb_strlen($pass) < 10) {
            $err = 'كلمة المرور 10 أحرف على الأقل';
        } elseif (post('name') === '' || post('business_name') === '') {
            $err = 'كل الحقول مطلوبة';
        } else {
            q('INSERT INTO users (email, name, password) VALUES (?, ?, ?)', [$email, post('name'), password_hash($pass, PASSWORD_DEFAULT)]);
            q('INSERT OR REPLACE INTO settings (k, v) VALUES (?, ?)', ['business_name', post('business_name')]);
            attempt_login($email, $pass);
            flash('أهلاً بك. أكمل بيانات المنشأة والرقم الضريبي.');
            redirect(url('settings'));
        }
    }
    layout('إعداد', view_login($err, true), false);
    exit;
}

if ($r === 'login') {
    $err = '';
    if ($isPost) {
        if ($wait = login_blocked($ip)) {
            $err = 'محاولات كثيرة. أعد المحاولة بعد ' . (int) ceil($wait / 60) . ' دقيقة';
        } elseif (attempt_login(post('email'), (string) ($_POST['password'] ?? ''))) {
            redirect(url('dashboard'));
        } else {
            login_failed($ip);
            $err = 'البريد أو كلمة المرور غير صحيحة';
        }
    }
    layout('دخول', view_login($err), false);
    exit;
}

$me = require_login();

try {
    switch ($r) {
        case 'logout':
            if ($isPost) {
                $_SESSION = [];
                session_destroy();
            }
            redirect(url('login'));

        case 'dashboard':
            layout('الرئيسية', view_dashboard());
            break;

        case 'invoices':
            layout('الفواتير', view_invoices());
            break;

        case 'invoice':
            $inv = invoice($id) ?? throw new RuntimeException('الفاتورة غير موجودة');
            layout($inv['number'] ?? 'مسودة', view_invoice($inv));
            break;

        case 'invoice.new':
        case 'invoice.edit':
            $inv = $r === 'invoice.edit' ? (invoice($id) ?? throw new RuntimeException('الفاتورة غير موجودة')) : null;
            if ($inv && $inv['status'] !== 'draft') {
                flash('لا تُعدَّل إلا المسودات', 'err');
                redirect(url('invoice', ['id' => $id]));
            }
            if ($isPost) {
                try {
                    [$fields, $lines] = invoice_from_post($_POST);
                    $newId = save_invoice($inv['id'] ?? null, $fields, $lines);
                    flash('حُفظت المسودة');
                    redirect(url('invoice', ['id' => $newId]));
                } catch (InvalidArgumentException $ex) {
                    flash($ex->getMessage(), 'err');
                    layout('فاتورة', view_invoice_form($inv, $_POST));
                    break;
                }
            }
            layout('فاتورة', view_invoice_form($inv));
            break;

        case 'invoice.issue':
        case 'invoice.void':
        case 'invoice.delete':
        case 'invoice.duplicate':
            if (!$isPost) {
                redirect(url('invoice', ['id' => $id]));
            }
            $inv = invoice($id) ?? throw new RuntimeException('الفاتورة غير موجودة');
            if ($r === 'invoice.issue') {
                flash('صدرت الفاتورة ' . issue_invoice($id));
            } elseif ($r === 'invoice.void') {
                if ($inv['status'] !== 'issued') {
                    throw new InvalidArgumentException('لا تُلغى إلا الفواتير الصادرة');
                }
                q("UPDATE invoices SET status = 'void' WHERE id = ?", [$id]);
                flash('أُلغيت الفاتورة وبقي رقمها في السجل');
            } elseif ($r === 'invoice.delete') {
                if ($inv['status'] !== 'draft') {
                    throw new InvalidArgumentException('لا تُحذف إلا المسودات');
                }
                q('DELETE FROM invoices WHERE id = ?', [$id]);
                flash('حُذفت المسودة');
                redirect(url('invoices'));
            } else {
                $lines = array_map(fn ($i) => ['description' => $i['description'], 'qty' => (int) $i['qty'], 'price' => (int) $i['price']], $inv['items']);
                $fields = ['client_id' => $inv['client_id'], 'issue_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+' . (int) setting('due_days') . ' days')),
                    'currency' => $inv['currency'], 'vat_bp' => $inv['vat_bp'], 'notes' => $inv['notes']]
                    + array_intersect_key(totals($lines, (int) $inv['discount'], (int) $inv['vat_bp']), array_flip(['discount', 'subtotal', 'vat', 'total']));
                $id = save_invoice(null, $fields, $lines);
                flash('أُنشئت مسودة جديدة من الفاتورة');
            }
            redirect(url('invoice', ['id' => $id]));

        case 'payment.add':
            if ($isPost) {
                add_payment($id, post('amount'), post('paid_on'), post('method'), post('note'));
                flash('سُجلت الدفعة');
            }
            redirect(url('invoice', ['id' => $id]));

        case 'payment.delete':
            $p = one('SELECT invoice_id FROM payments WHERE id = ?', [$id]) ?? throw new RuntimeException('الدفعة غير موجودة');
            if ($isPost) {
                q('DELETE FROM payments WHERE id = ?', [$id]);
                flash('حُذفت الدفعة');
            }
            redirect(url('invoice', ['id' => $p['invoice_id']]));

        case 'clients':
            layout('العملاء', view_clients());
            break;

        case 'client.new':
        case 'client.edit':
            $c = $r === 'client.edit' ? (one('SELECT * FROM clients WHERE id = ?', [$id]) ?? throw new RuntimeException('العميل غير موجود')) : null;
            if ($isPost) {
                $vat = preg_replace('/\s+/', '', post('vat_number'));
                $email = post('email');
                $err = post('name') === '' ? 'الاسم مطلوب' : (!valid_vat_number($vat) ? 'الرقم الضريبي 15 رقماً يبدأ وينتهي بـ 3'
                    : ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL) ? 'بريد غير صالح' : ''));
                if ($err) {
                    flash($err, 'err');
                    layout('عميل', view_client_form($c, $_POST));
                    break;
                }
                $vals = [mb_substr(post('name'), 0, 150), $vat, $email, mb_substr(post('phone'), 0, 30), mb_substr(post('address'), 0, 500)];
                if ($c) {
                    q('UPDATE clients SET name = ?, vat_number = ?, email = ?, phone = ?, address = ? WHERE id = ?', [...$vals, $c['id']]);
                } else {
                    q('INSERT INTO clients (name, vat_number, email, phone, address) VALUES (?, ?, ?, ?, ?)', $vals);
                }
                flash('حُفظ العميل');
                redirect(url('clients'));
            }
            layout('عميل', view_client_form($c));
            break;

        case 'settings':
            if ($isPost) {
                $vat = preg_replace('/\s+/', '', post('vat_number'));
                $rate = post('vat');
                if (!valid_vat_number($vat)) {
                    throw new InvalidArgumentException('الرقم الضريبي 15 رقماً يبدأ وينتهي بـ 3');
                }
                if (!preg_match('/^\d{1,2}(\.\d{1,2})?$/', $rate)) {
                    throw new InvalidArgumentException('نسبة الضريبة غير صالحة');
                }
                currency(post('currency'));
                $vals = ['business_name' => post('business_name'), 'vat_number' => $vat, 'address' => post('address'), 'currency' => post('currency'),
                    'vat_bp' => (string) (int) round((float) $rate * 100), 'prefix' => preg_replace('/[^A-Za-z0-9\-_\/]/', '', post('prefix')),
                    'due_days' => (string) max(0, min(365, (int) post('due_days'))), 'footer' => post('footer')];
                foreach ($vals as $k => $v) {
                    q('INSERT OR REPLACE INTO settings (k, v) VALUES (?, ?)', [$k, mb_substr($v, 0, 500)]);
                }
                flash('حُفظت الإعدادات');
                redirect(url('settings'));
            }
            layout('الإعدادات', view_settings());
            break;

        case 'export':
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="invoices-' . date('Y-m-d') . '.csv"');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM كي يفتح Excel العربية صحيحة
            fputcsv($out, ['الرقم', 'العميل', 'الرقم الضريبي للعميل', 'التاريخ', 'الاستحقاق', 'العملة', 'المجموع', 'الخصم', 'الضريبة', 'الإجمالي', 'المدفوع', 'الحالة']);
            foreach (q('SELECT id FROM invoices ORDER BY id')->fetchAll() as $row) {
                $i = invoice((int) $row['id']);
                $m = fn ($v) => fmt_money((int) $v, $i['currency'], false);
                // خلية تبدأ بـ = أو + أو - أو @ قد ينفذها Excel كصيغة؛ نسبقها بفاصلة عليا
                $safe = fn ($s) => preg_match('/^[=+\-@\t\r]/', (string) $s) ? "'" . $s : (string) $s;
                fputcsv($out, [$i['number'] ?? 'مسودة', $safe($i['client_name']), $i['client_vat'], $i['issue_date'], $i['due_date'], $i['currency'],
                    $m($i['subtotal']), $m($i['discount']), $m($i['vat']), $m($i['total']), $m($i['paid']), STATE_LABEL[$i['state']]]);
            }
            exit;

        default:
            http_response_code(404);
            layout('غير موجود', '<h1>الصفحة غير موجودة</h1>');
    }
} catch (InvalidArgumentException | RuntimeException $ex) {
    flash($ex->getMessage(), 'err');
    // نرجع للصفحة السابقة فقط إن كانت من موقعنا، فلا يصير الخطأ تحويلاً مفتوحاً لموقع آخر
    $back = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $same = parse_url($back, PHP_URL_HOST) === ($_SERVER['HTTP_HOST'] ?? '') && ($q = parse_url($back, PHP_URL_QUERY));
    redirect($same ? '?' . $q : url('dashboard'));
}
