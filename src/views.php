<?php
declare(strict_types=1);

function layout(string $title, string $body, bool $nav = true): void
{
    $f = flash();
    $u = $nav ? user() : null;
    $links = [['dashboard', 'الرئيسية'], ['invoices', 'الفواتير'], ['clients', 'العملاء'], ['settings', 'الإعدادات']];
    $r = $_GET['r'] ?? 'dashboard';
    echo '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">',
    '<title>', e($title), ' · ', e(setting('business_name')), '</title><link rel="stylesheet" href="assets/app.css"></head><body>';
    if ($u) {
        echo '<header class="top no-print"><a class="brand" href="', url('dashboard'), '">', e(setting('business_name')), '</a><nav>';
        foreach ($links as [$k, $label]) {
            echo '<a href="', url($k), '"', str_starts_with($r, rtrim($k, 's')) ? ' class="on"' : '', '>', $label, '</a>';
        }
        echo '</nav><form method="post" action="', url('logout'), '">', csrf_field(), '<button class="link">خروج</button></form></header>';
    }
    echo '<main>';
    if ($f) {
        echo '<div class="flash ', e($f[1]), ' no-print">', e($f[0]), '</div>';
    }
    echo $body, '</main><script src="assets/qrcode.js"></script><script src="assets/app.js"></script></body></html>';
}

function money_input(string $name, string $value, string $attrs = ''): string
{
    return '<input name="' . e($name) . '" value="' . e($value) . '" inputmode="decimal" dir="ltr" ' . $attrs . '>';
}

function state_badge(string $s): string
{
    return '<span class="badge s-' . e($s) . '">' . e(STATE_LABEL[$s] ?? $s) . '</span>';
}

function view_dashboard(): string
{
    $n = dashboard_numbers();
    $c = setting('currency');
    $recent = q("SELECT i.id FROM invoices i ORDER BY i.id DESC LIMIT 8")->fetchAll();
    $h = '<h1>الرئيسية</h1><div class="kpis">'
        . '<div><b>' . fmt_money($n['outstanding'], $c) . '</b><span>' . ($n['open_count'] ? 'مستحق لك في ' . ar_count($n['open_count'], 'فاتورة', 'فاتورتين', 'فواتير') : 'لا فواتير مستحقة') . '</span></div>'
        . '<div class="' . ($n['overdue'] ? 'warn' : '') . '"><b>' . fmt_money($n['overdue'], $c) . '</b><span>' . ($n['overdue_count'] ? 'متأخر في ' . ar_count($n['overdue_count'], 'فاتورة', 'فاتورتين', 'فواتير') : 'لا فواتير متأخرة') . '</span></div>'
        . '<div><b>' . fmt_money($n['paid_month'], $c) . '</b><span>تحصيل هذا الشهر</span></div></div>'
        . '<p><a class="btn primary" href="' . url('invoice.new') . '">+ فاتورة جديدة</a></p>';
    return $h . invoices_table(array_map(fn ($r) => invoice((int) $r['id']), $recent));
}

function invoices_table(array $list): string
{
    if (!$list) {
        return '<p class="muted">لا فواتير بعد.</p>';
    }
    $h = '<div class="table"><table><thead><tr><th>الرقم</th><th>العميل</th><th>التاريخ</th><th>الاستحقاق</th><th>الإجمالي</th><th>المتبقي</th><th>الحالة</th></tr></thead><tbody>';
    foreach ($list as $i) {
        $h .= '<tr><td><a href="' . url('invoice', ['id' => $i['id']]) . '" dir="ltr">' . e($i['number'] ?? 'مسودة #' . $i['id']) . '</a></td><td>' . e($i['client_name'])
            . '</td><td>' . e($i['issue_date']) . '</td><td>' . e($i['due_date']) . '</td><td class="num">' . fmt_money((int) $i['total'], $i['currency'])
            . '</td><td class="num">' . ($i['status'] === 'issued' ? fmt_money($i['balance'], $i['currency']) : '—') . '</td><td>' . state_badge($i['state']) . '</td></tr>';
    }
    return $h . '</tbody></table></div>';
}

function view_invoices(): string
{
    $state = $_GET['state'] ?? '';
    $s = trim((string) ($_GET['q'] ?? ''));
    $sql = 'SELECT i.id FROM invoices i JOIN clients c ON c.id = i.client_id';
    $args = [];
    if ($s !== '') {
        $sql .= " WHERE (i.number LIKE ? ESCAPE '\\' OR c.name LIKE ? ESCAPE '\\')";
        $like = '%' . addcslashes($s, '%_\\') . '%';
        $args = [$like, $like];
    }
    $list = array_map(fn ($r) => invoice((int) $r['id']), q($sql . ' ORDER BY i.id DESC LIMIT 500', $args)->fetchAll());
    if (isset(STATE_LABEL[$state])) {
        $list = array_values(array_filter($list, fn ($i) => $i['state'] === $state));
    }
    $h = '<h1>الفواتير</h1><form class="filters"><input type="hidden" name="r" value="invoices"><input name="q" value="' . e($s) . '" placeholder="رقم أو عميل">'
        . '<select name="state"><option value="">كل الحالات</option>';
    foreach (STATE_LABEL as $k => $v) {
        $h .= '<option value="' . $k . '"' . ($state === $k ? ' selected' : '') . '>' . $v . '</option>';
    }
    $h .= '</select><button>بحث</button><a class="btn primary" href="' . url('invoice.new') . '">+ فاتورة</a>'
        . '<a class="btn" href="' . url('export') . '">تصدير CSV</a></form>';
    return $h . invoices_table($list);
}

function view_invoice_form(?array $inv, array $old = []): string
{
    $clients = q('SELECT id, name FROM clients ORDER BY name')->fetchAll();
    if (!$clients) {
        return '<h1>فاتورة جديدة</h1><p>أضف عميلاً أولاً. <a class="btn primary" href="' . url('client.new') . '">+ عميل</a></p>';
    }
    $cur = $old['currency'] ?? $inv['currency'] ?? setting('currency');
    $v = fn ($k, $d = '') => (string) ($old[$k] ?? $d);
    $items = [];
    if ($old) {
        foreach ((array) ($old['desc'] ?? []) as $i => $d) {
            $items[] = [$d, $old['qty'][$i] ?? '', $old['price'][$i] ?? ''];
        }
    } elseif ($inv) {
        foreach ($inv['items'] as $it) {
            $items[] = [$it['description'], fmt_qty((int) $it['qty']), fmt_money((int) $it['price'], $cur, false)];
        }
    }
    $items[] = ['', '', ''];
    $today = date('Y-m-d');
    $h = '<h1>' . ($inv ? 'تعديل مسودة #' . $inv['id'] : 'فاتورة جديدة') . '</h1>'
        . '<form method="post" class="invoice-form" data-currency-digits="' . minor_digits($cur) . '">' . csrf_field()
        . '<div class="grid"><label>العميل<select name="client_id" required>';
    foreach ($clients as $c) {
        $sel = (string) $c['id'] === $v('client_id', (string) ($inv['client_id'] ?? ($_GET['client'] ?? ''))) ? ' selected' : '';
        $h .= '<option value="' . $c['id'] . '"' . $sel . '>' . e($c['name']) . '</option>';
    }
    $h .= '</select></label>'
        . '<label>تاريخ الإصدار<input type="date" name="issue_date" value="' . e($v('issue_date', $inv['issue_date'] ?? $today)) . '" required></label>'
        . '<label>الاستحقاق<input type="date" name="due_date" value="' . e($v('due_date', $inv['due_date'] ?? date('Y-m-d', strtotime('+' . (int) setting('due_days') . ' days')))) . '" required></label>'
        . '<label>العملة<select name="currency">';
    foreach (CURRENCIES as $code => $c) {
        $h .= '<option value="' . $code . '"' . ($code === $cur ? ' selected' : '') . '>' . $code . ' — ' . $c[1] . '</option>';
    }
    $vat = $v('vat', $inv ? rtrim(rtrim(number_format($inv['vat_bp'] / 100, 2, '.', ''), '0'), '.') : rtrim(rtrim(number_format((int) setting('vat_bp') / 100, 2, '.', ''), '0'), '.'));
    $h .= '</select></label><label>الضريبة %<input name="vat" value="' . e($vat) . '" inputmode="decimal" dir="ltr" class="vat"></label></div>'
        . '<div class="table"><table class="lines"><thead><tr><th>الوصف</th><th>الكمية</th><th>سعر الوحدة</th><th>المبلغ</th><th></th></tr></thead><tbody>';
    foreach ($items as [$d, $q, $p]) {
        $h .= '<tr><td><input name="desc[]" value="' . e($d) . '" maxlength="300"></td><td><input name="qty[]" value="' . e($q) . '" inputmode="decimal" dir="ltr" class="qty"></td>'
            . '<td>' . money_input('price[]', $p, 'class="price"') . '</td><td class="num amount"></td><td><button type="button" class="link del" title="حذف">✕</button></td></tr>';
    }
    $disc = $v('discount', $inv && $inv['discount'] ? fmt_money((int) $inv['discount'], $cur, false) : '');
    $h .= '</tbody></table></div><p><button type="button" class="btn add-line">+ بند</button></p>'
        . '<div class="sum"><div>المجموع <span class="num" data-t="subtotal"></span></div>'
        . '<div>الخصم ' . money_input('discount', $disc, 'class="discount"') . '</div>'
        . '<div>الضريبة <span class="num" data-t="vat"></span></div><div class="total">الإجمالي <span class="num" data-t="total"></span></div></div>'
        . '<label>ملاحظات<textarea name="notes" rows="3" maxlength="2000">' . e($v('notes', $inv['notes'] ?? '')) . '</textarea></label>'
        . '<p class="muted">الحساب النهائي يتم في الخادم بأعداد صحيحة. الأرقام هنا للمعاينة.</p>'
        . '<p><button class="btn primary">حفظ المسودة</button> <a class="btn" href="' . ($inv ? url('invoice', ['id' => $inv['id']]) : url('invoices')) . '">إلغاء</a></p></form>';
    return $h;
}

function view_invoice(array $inv): string
{
    $c = $inv['currency'];
    $isSimplified = $inv['client_vat'] === '';
    $title = $inv['status'] === 'draft' ? 'مسودة فاتورة' : ($isSimplified ? 'فاتورة ضريبية مبسطة' : 'فاتورة ضريبية');
    $actions = '<div class="actions no-print">';
    if ($inv['status'] === 'draft') {
        $actions .= '<a class="btn" href="' . url('invoice.edit', ['id' => $inv['id']]) . '">تعديل</a>'
            . post_button('invoice.issue', $inv['id'], 'إصدار وترقيم', 'primary', 'بعد الإصدار لا يمكن تعديل الفاتورة. متابعة؟')
            . post_button('invoice.delete', $inv['id'], 'حذف', 'danger', 'حذف المسودة نهائياً؟');
    }
    if ($inv['status'] === 'issued') {
        $actions .= post_button('invoice.void', $inv['id'], 'إلغاء الفاتورة', 'danger', 'تبقى الفاتورة برقمها وتُعلَّم ملغاة. متابعة؟');
    }
    $actions .= post_button('invoice.duplicate', $inv['id'], 'نسخ إلى مسودة', '', '')
        . '<button class="btn print">طباعة / PDF</button><a class="btn" href="' . url('invoices') . '">رجوع</a></div>';

    $h = $actions . '<article class="paper"><div class="head"><div><h2>' . e(setting('business_name')) . '</h2><p>' . nl2br(e(setting('address'))) . '</p>'
        . (setting('vat_number') ? '<p>الرقم الضريبي: <span dir="ltr">' . e(setting('vat_number')) . '</span></p>' : '')
        . '</div><div class="meta"><h1>' . $title . '</h1><table>'
        . '<tr><th>رقم الفاتورة</th><td dir="ltr">' . e($inv['number'] ?? '—') . '</td></tr>'
        . '<tr><th>تاريخ الإصدار</th><td>' . e($inv['issue_date']) . '</td></tr><tr><th>الاستحقاق</th><td>' . e($inv['due_date']) . '</td></tr>'
        . '<tr><th>الحالة</th><td>' . state_badge($inv['state']) . '</td></tr></table></div></div>'
        . '<div class="to"><h3>إلى</h3><p><b>' . e($inv['client_name']) . '</b><br>' . nl2br(e($inv['client_address']))
        . ($inv['client_vat'] ? '<br>الرقم الضريبي: <span dir="ltr">' . e($inv['client_vat']) . '</span>' : '') . '</p></div>'
        . '<table class="items"><thead><tr><th>#</th><th>الوصف</th><th>الكمية</th><th>سعر الوحدة</th><th>المبلغ</th></tr></thead><tbody>';
    foreach ($inv['items'] as $it) {
        $h .= '<tr><td>' . $it['pos'] . '</td><td>' . e($it['description']) . '</td><td class="num">' . fmt_qty((int) $it['qty'])
            . '</td><td class="num">' . fmt_money((int) $it['price'], $c, false) . '</td><td class="num">' . fmt_money((int) $it['amount'], $c, false) . '</td></tr>';
    }
    $rate = rtrim(rtrim(number_format($inv['vat_bp'] / 100, 2), '0'), '.');
    $h .= '</tbody></table><div class="bottom"><div class="words"><p>' . e(tafqeet((int) $inv['total'], $c)) . '</p>';
    if ($inv['status'] === 'issued' && setting('vat_number')) {
        $h .= '<div class="qr" data-qr="' . e(invoice_qr($inv)) . '" title="رمز QR للفاتورة"></div>';
    }
    $h .= '</div><table class="totals"><tr><th>المجموع</th><td class="num">' . fmt_money((int) $inv['subtotal'], $c) . '</td></tr>'
        . ($inv['discount'] ? '<tr><th>الخصم</th><td class="num">-' . fmt_money((int) $inv['discount'], $c) . '</td></tr>' : '')
        . '<tr><th>ضريبة القيمة المضافة ' . $rate . '%</th><td class="num">' . fmt_money((int) $inv['vat'], $c) . '</td></tr>'
        . '<tr class="grand"><th>الإجمالي</th><td class="num">' . fmt_money((int) $inv['total'], $c) . '</td></tr>';
    if ($inv['paid']) {
        $h .= '<tr><th>المدفوع</th><td class="num">' . fmt_money($inv['paid'], $c) . '</td></tr><tr class="grand"><th>المتبقي</th><td class="num">' . fmt_money($inv['balance'], $c) . '</td></tr>';
    }
    $h .= '</table></div>' . ($inv['notes'] ? '<p class="notes">' . nl2br(e($inv['notes'])) . '</p>' : '')
        . '<footer>' . e(setting('footer')) . '</footer></article>';

    if ($inv['status'] === 'issued') {
        $h .= '<section class="no-print"><h2>الدفعات</h2>';
        if ($inv['payments']) {
            $h .= '<div class="table"><table><thead><tr><th>التاريخ</th><th>المبلغ</th><th>الطريقة</th><th>ملاحظة</th><th></th></tr></thead><tbody>';
            foreach ($inv['payments'] as $p) {
                $h .= '<tr><td>' . e($p['paid_on']) . '</td><td class="num">' . fmt_money((int) $p['amount'], $c) . '</td><td>' . e($p['method']) . '</td><td>' . e($p['note'])
                    . '</td><td>' . post_button('payment.delete', (int) $p['id'], 'حذف', 'link', 'حذف الدفعة؟') . '</td></tr>';
            }
            $h .= '</tbody></table></div>';
        }
        if ($inv['balance'] > 0) {
            $h .= '<form method="post" action="' . url('payment.add', ['id' => $inv['id']]) . '" class="inline">' . csrf_field()
                . money_input('amount', fmt_money($inv['balance'], $c, false), 'required') . '<input type="date" name="paid_on" value="' . date('Y-m-d') . '" required>'
                . '<select name="method"><option>تحويل بنكي</option><option>نقداً</option><option>بطاقة</option><option>أخرى</option></select>'
                . '<input name="note" placeholder="ملاحظة" maxlength="200"><button class="btn primary">تسجيل دفعة</button></form>';
        }
        $h .= '</section>';
    }
    return $h;
}

function post_button(string $route, int $id, string $label, string $class, string $confirm): string
{
    return '<form method="post" action="' . url($route, ['id' => $id]) . '" class="inline">' . csrf_field()
        . '<button class="btn ' . $class . '"' . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . e($label) . '</button></form>';
}

function view_clients(): string
{
    $rows = q("SELECT c.*, COUNT(i.id) n FROM clients c LEFT JOIN invoices i ON i.client_id = c.id AND i.status = 'issued' GROUP BY c.id ORDER BY c.name")->fetchAll();
    $h = '<h1>العملاء</h1><p><a class="btn primary" href="' . url('client.new') . '">+ عميل</a></p>';
    if (!$rows) {
        return $h . '<p class="muted">لا عملاء بعد.</p>';
    }
    $h .= '<div class="table"><table><thead><tr><th>الاسم</th><th>الرقم الضريبي</th><th>البريد</th><th>الجوال</th><th>فواتير</th><th></th></tr></thead><tbody>';
    foreach ($rows as $c) {
        $h .= '<tr><td>' . e($c['name']) . '</td><td dir="ltr">' . e($c['vat_number']) . '</td><td dir="ltr">' . e($c['email']) . '</td><td dir="ltr">' . e($c['phone'])
            . '</td><td>' . $c['n'] . '</td><td><a href="' . url('client.edit', ['id' => $c['id']]) . '">تعديل</a> · <a href="' . url('invoice.new', ['client' => $c['id']]) . '">فاتورة</a></td></tr>';
    }
    return $h . '</tbody></table></div>';
}

function view_client_form(?array $c, array $old = []): string
{
    $v = fn ($k) => e((string) ($old[$k] ?? $c[$k] ?? ''));
    return '<h1>' . ($c ? 'تعديل عميل' : 'عميل جديد') . '</h1><form method="post" class="card">' . csrf_field()
        . '<label>الاسم<input name="name" value="' . $v('name') . '" required maxlength="150"></label>'
        . '<label>الرقم الضريبي (اختياري، 15 رقماً)<input name="vat_number" value="' . $v('vat_number') . '" dir="ltr" inputmode="numeric" maxlength="15"></label>'
        . '<label>البريد<input type="email" name="email" value="' . $v('email') . '" dir="ltr" maxlength="150"></label>'
        . '<label>الجوال<input name="phone" value="' . $v('phone') . '" dir="ltr" maxlength="30"></label>'
        . '<label>العنوان<textarea name="address" rows="3" maxlength="500">' . $v('address') . '</textarea></label>'
        . '<p><button class="btn primary">حفظ</button> <a class="btn" href="' . url('clients') . '">إلغاء</a></p></form>';
}

function view_settings(): string
{
    $v = fn ($k) => e(setting($k));
    $h = '<h1>الإعدادات</h1><form method="post" class="card">' . csrf_field()
        . '<label>اسم المنشأة<input name="business_name" value="' . $v('business_name') . '" required maxlength="150"></label>'
        . '<label>الرقم الضريبي (يظهر رمز QR عند تعبئته)<input name="vat_number" value="' . $v('vat_number') . '" dir="ltr" maxlength="15"></label>'
        . '<label>العنوان<textarea name="address" rows="3">' . $v('address') . '</textarea></label>'
        . '<div class="grid"><label>العملة الافتراضية<select name="currency">';
    foreach (CURRENCIES as $code => $c) {
        $h .= '<option' . ($code === setting('currency') ? ' selected' : '') . '>' . $code . '</option>';
    }
    return $h . '</select></label><label>الضريبة %<input name="vat" value="' . e((string) ((int) setting('vat_bp') / 100)) . '" dir="ltr"></label>'
        . '<label>بادئة الترقيم<input name="prefix" value="' . $v('prefix') . '" dir="ltr" maxlength="10"></label>'
        . '<label>أيام الاستحقاق<input name="due_days" value="' . $v('due_days') . '" dir="ltr" inputmode="numeric"></label></div>'
        . '<label>تذييل الفاتورة<input name="footer" value="' . $v('footer') . '" maxlength="200"></label>'
        . '<p><button class="btn primary">حفظ</button></p></form>';
}

function view_login(string $err = '', bool $setup = false): string
{
    $h = '<div class="auth"><h1>' . ($setup ? 'إعداد أول مرة' : 'تسجيل الدخول') . '</h1>' . ($err ? '<div class="flash err">' . e($err) . '</div>' : '')
        . '<form method="post" class="card">' . csrf_field();
    if ($setup) {
        $h .= '<label>اسم المنشأة<input name="business_name" required></label><label>اسمك<input name="name" required></label>';
    }
    return $h . '<label>البريد<input type="email" name="email" dir="ltr" required autocomplete="username"></label>'
        . '<label>كلمة المرور' . ($setup ? ' (10 أحرف على الأقل)' : '') . '<input type="password" name="password" required autocomplete="' . ($setup ? 'new-password' : 'current-password') . '"></label>'
        . '<button class="btn primary">' . ($setup ? 'إنشاء الحساب' : 'دخول') . '</button></form></div>';
}
