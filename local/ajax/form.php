<?php
// Заявки с сайта: сначала запись в ИБ form_requests, потом письмо BT_FORM_REQUEST
define('STOP_STATISTICS', true);
define('NO_AGENT_CHECK', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;
use Bitrix\Main\Loader;

header('Content-Type: application/json; charset=utf-8');
$req = Context::getCurrent()->getRequest();
$out = function (int $code, array $data) {
    http_response_code($code);
    die(json_encode($data, JSON_UNESCAPED_UNICODE));
};
if (!$req->isPost()) {
    $out(405, ['ok' => false, 'error' => 'method']);
}
if (!check_bitrix_sessid()) {
    $out(403, ['ok' => false, 'error' => 'sessid']);
}
Loader::includeModule('iblock');

$rules = [
    'lead' => ['name', 'phone'],
    'contact' => ['name', 'phone'],
    'write' => ['name', 'phone'],
    'subscribe' => ['email'],
];
$form = (string)$req->getPost('form');
if (!isset($rules[$form])) {
    $out(400, ['ok' => false, 'error' => 'form']);
}
$v = fn(string $k, int $max) => mb_substr(trim(preg_replace('/\s+/u', ' ', (string)$req->getPost($k))), 0, $max);
$d = [
    'name' => $v('name', 100), 'phone' => $v('phone', 30), 'email' => $v('email', 100),
    'topic' => $v('topic', 150) ?: 'Заявка с сайта', 'page' => preg_match('~^/[^\s]*$~', (string)$req->getPost('page')) ? mb_substr((string)$req->getPost('page'), 0, 255) : '',
    'message' => mb_substr(trim((string)$req->getPost('message')), 0, 2000),
];
// товар, модель кофемашины, компания — первой строкой сообщения
if ($product = $v('product', 255)) {
    $d['message'] = 'Товар: ' . $product . ($d['message'] !== '' ? "\n" . $d['message'] : '');
}
if ($company = $v('company', 150)) {
    $d['message'] = 'Компания: ' . $company . ($d['message'] !== '' ? "
" . $d['message'] : '');
}
if ($model = $v('model', 150)) {
    $d['message'] = 'Модель: ' . $model . ($d['message'] !== '' ? "\n" . $d['message'] : '');
}

// ловушка для ботов: поле скрыто от людей — делаем вид, что всё хорошо
if ((string)$req->getPost('website') !== '') {
    bt_ip_hit('BT_HONEYPOT', 'form:' . mb_substr($form, 0, 40));
    $out(200, ['ok' => true, 'goal' => false]);
}
// человек не заполнит форму быстрее 3 с после захода; время сервера главнее времени браузера, без обоих — пропускаем
$t = (string)$req->getPost('t');
$ms = bt_visit_ms() ?: $t;
if ($t !== '' && (int)$t < 3000 || $ms !== '' && (int)$ms < 3000) {
    bt_ip_hit('BT_TOO_FAST', 'form:' . mb_substr($form, 0, 40));
    $out(200, ['ok' => true, 'goal' => false]);
}

$errors = [];
foreach ($rules[$form] as $k) {
    if ($d[$k] === '') {
        $errors[$k] = 'Это поле нужно заполнить';
    }
}
if ($d['name'] !== '' && mb_strlen($d['name']) < 2) {
    $errors['name'] = 'Как к вам обращаться? Минимум 2 символа';
}
$digits = preg_replace('/\D/', '', $d['phone']);
if ($d['phone'] !== '' && !(strlen($digits) === 11 && in_array($digits[0], ['7', '8'], true))) {
    $errors['phone'] = 'Введите номер полностью: +7 и 10 цифр';
}
if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
    $errors['email'] = 'Проверьте адрес: нужен формат mail@company.ru';
}
if ($req->getPost('agree') !== 'Y') {
    $errors['agree'] = 'Нужно согласие с условиями';
}
if ($errors) {
    $out(200, ['ok' => false, 'errors' => $errors]);
}

// подписка на журнал — не заявка: свой список подписчиков, адрес подтверждается письмом
if ($form === 'subscribe') {
    if (time() - (int)($_SESSION['BT_FORM_LAST'] ?? 0) < 15 || bt_ip_flood('BT_JOURNAL_SUB', 5, 600)) {
        $out(429, ['ok' => false, 'error' => 'rate', 'message' => 'Слишком много подписок подряд. Попробуйте через 10 минут.']);
    }
    bt_journal_subscribe($d['email']) or $out(500, ['ok' => false, 'error' => 'save']);
    $_SESSION['BT_FORM_LAST'] = time();
    bt_ip_hit('BT_JOURNAL_SUB');
    $out(200, ['ok' => true]);
}

// антиспам: раз в 15 с на сессию и 5 заявок за 10 мин с IP; администраторов не ограничиваем
$ip = (string)$req->getRemoteAddress();
$ibId = bt_iblock('form_requests');
$isAdmin = $USER->IsAdmin();
if (!$isAdmin && time() - (int)($_SESSION['BT_FORM_LAST'] ?? 0) < 15) {
    $out(429, ['ok' => false, 'error' => 'rate', 'message' => 'Заявка уже отправлена. Повторить можно через несколько секунд.']);
}
$recent = (int)CIBlockElement::GetList([], ['IBLOCK_ID' => $ibId, '=PROPERTY_IP' => $ip,
    '>=DATE_CREATE' => ConvertTimeStamp(time() - 600, 'FULL')], []);
if (!$isAdmin && $recent >= 5) {
    $out(429, ['ok' => false, 'error' => 'rate', 'message' => 'Слишком много заявок подряд. Позвоните нам или попробуйте позже.']);
}

if ($d['phone'] !== '') {
    $d['phone'] = '+7 ' . substr($digits, 1, 3) . ' ' . substr($digits, 4, 3) . '-' . substr($digits, 7, 2) . '-' . substr($digits, 9, 2);
}
// папка = код цели Метрики; неизвестная форма — в окно «Оставить заявку»,
// старые коды из закэшированного у посетителя скрипта — в папку объединённой формы
$folder = static function (string $code) use ($ibId): int {
    $s = CIBlockSection::GetList([], ['IBLOCK_ID' => $ibId, '=CODE' => $code, 'CHECK_PERMISSIONS' => 'N'], false, ['ID'])->Fetch();
    return (int)($s['ID'] ?? 0);
};
$goal = (string)$req->getPost('goal');
$goal = ['bt_lead_arenda_model' => 'bt_lead_arenda', 'bt_lead_menu' => 'bt_lead_other'][$goal] ?? $goal;
$sectionId = preg_match('/^bt_[a-z_]{2,40}$/', $goal) ? $folder($goal) : 0;
$sectionId = $sectionId ?: $folder('bt_lead_other');
$suspect = !$isAdmin && bt_lead_suspect($form, $d['email'], $d['message'], $ms);
$warn = $isAdmin || $suspect ? [] : bt_lead_warn($form, $d['message'], $ms, $d['name'], $d['phone']);
$status = CIBlockPropertyEnum::GetList([], ['IBLOCK_ID' => $ibId, 'CODE' => 'STATUS', 'XML_ID' => $suspect || $warn ? 'suspect' : 'new'])->Fetch();
$el = new CIBlockElement();
$id = (int)$el->Add([
    'IBLOCK_ID' => $ibId, 'ACTIVE' => 'Y', 'ACTIVE_FROM' => ConvertTimeStamp(time(), 'FULL'), 'IBLOCK_SECTION_ID' => $sectionId ?: false,
    'NAME' => $d['topic'] . ' — ' . ($d['name'] ?: $d['email']),
    'PROPERTY_VALUES' => ['CLIENT_NAME' => $d['name'], 'PHONE' => $d['phone'], 'EMAIL' => $d['email'], 'TOPIC' => $d['topic'],
        'MESSAGE' => $d['message'], 'PAGE' => $d['page'], 'IP' => $ip, 'USER_ID' => $USER->IsAuthorized() ? (int)$USER->GetID() : '',
        'STATUS' => $status ? (int)$status['ID'] : false, 'BEHAVIOR' => bt_lead_behavior((string)$req->getPost('act'), $t)],
]);
if (!$id) {
    $out(500, ['ok' => false, 'error' => 'save']);
}
$_SESSION['BT_FORM_LAST'] = time();
// подозрительная заявка остаётся в админке, письмо не отправляем
if ($suspect) {
    $out(200, ['ok' => true, 'goal' => false]);
}

$host = (\CMain::IsHTTPS() ? 'https://' : 'http://') . $req->getHttpHost();
CEvent::Send('BT_FORM_REQUEST', SITE_ID, [
    'WARN' => $warn ? bt_mail_warn($warn) : '',
    'EMAIL_TO' => bt_notify_email(),
    'TOPIC' => $d['topic'], 'CLIENT_NAME' => $d['name'] ?: '—', 'PHONE' => $d['phone'] ?: '—', 'EMAIL' => $d['email'] ?: '—',
    'MESSAGE' => $d['message'] ?: '—', 'PAGE' => $d['page'] ? $host . $d['page'] : '—',
    'ROWS' => bt_mail_rows(array_filter([
        'Имя' => htmlspecialcharsbx($d['name']),
        'Телефон' => $d['phone'] !== '' ? '<a href="tel:' . preg_replace('/[^\d+]/', '', $d['phone']) . '" style="color:#0E0E0C;font-weight:700;text-decoration:none;white-space:nowrap">' . htmlspecialcharsbx($d['phone']) . '</a>' : '',
        'E-mail' => htmlspecialcharsbx($d['email']),
        'Сообщение' => nl2br(htmlspecialcharsbx($d['message'])),
        'Страница' => $d['page'] !== '' ? '<a href="' . htmlspecialcharsbx($host . $d['page']) . '" style="color:#0E0E0C">' . htmlspecialcharsbx($host . $d['page']) . '</a>' : '',
    ], fn($v) => $v !== '')),
    'ADMIN_URL' => $host . '/bitrix/admin/iblock_element_edit.php?IBLOCK_ID=' . $ibId . '&type=forms&ID=' . $id . '&lang=ru',
]);

$out(200, ['ok' => true] + ($warn ? ['goal' => false] : []));
