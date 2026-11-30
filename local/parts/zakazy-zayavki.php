<?php if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();
/** @global CMain $APPLICATION */

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Bitrix\Sale;

Loader::includeModule('sale');
Loader::includeModule('iblock');

$e = fn($s) => htmlspecialcharsbx((string)$s);
$rub = fn($v) => number_format((float)$v, (float)$v == floor((float)$v) ? 0 : 2, ',', ' ') . ' ₽';
$dt = fn($d) => $d ? FormatDate('j M Y, H:i', MakeTimeStamp((string)$d)) : '—';
$tel = fn($p) => $p !== '' ? '<a href="tel:' . $e(preg_replace('/[^\d+]/', '', $p)) . '">' . $e($p) . '</a>' : '';
$mail = fn($m) => $m !== '' ? '<a href="mailto:' . $e($m) . '">' . $e($m) . '</a>' : '';

$days = in_array($_GET['days'] ?? '', ['7', '30', '90', '0'], true) ? (int)$_GET['days'] : 30;
$showTest = ($_GET['test'] ?? '') === '1';
$url = fn(array $p) => '?' . http_build_query(array_merge(['days' => $days, 'test' => $showTest ? 1 : 0], $p));
$from = $days ? new DateTime(date('d.m.Y 00:00:00', strtotime('-' . ($days - 1) . ' days')), 'd.m.Y H:i:s') : null;

// тестовые: до запуска на beverteam.ru, от администраторов, с наших адресов уведомлений (и их +алиасов), «тест» в имени или комментарии
$launch = MakeTimeStamp('22.10.2026 00:00:00');
$norm = fn($m) => preg_replace('/\+[^@]*@/', '@', mb_strtolower(trim((string)$m)));
$testMails = array_values(array_filter(array_map($norm, explode(',', Option::get('bt', 'notify_bcc') . ',' . bt_notify_email()))));
$testUsers = array_column(\Bitrix\Main\UserGroupTable::getList(['filter' => ['=GROUP_ID' => 1], 'select' => ['USER_ID']])->fetchAll(), 'USER_ID', 'USER_ID');
if ($testMails) {
    foreach (\Bitrix\Main\UserTable::getList(['filter' => ['@EMAIL' => $testMails], 'select' => ['ID']]) as $u) {
        $testUsers[$u['ID']] = $u['ID'];
    }
}
$isTest = fn($uid, $mail, $date, $text = '') => MakeTimeStamp((string)$date) < $launch || isset($testUsers[(int)$uid])
    || ($mail !== '' && in_array($norm($mail), $testMails, true)) || preg_match('/тест|test/iu', $text);
$orderTest = fn(Sale\Order $o) => $isTest($o->getUserId(), (string)($o->getPropertyCollection()->getUserEmail()?->getValue() ?? ''), $o->getDateInsert(),
    ($o->getPropertyCollection()->getPayerName()?->getValue() ?? '') . ' ' . $o->getField('USER_DESCRIPTION'));

// заказы
$stNames = Sale\OrderStatus::getAllStatusesNames('ru');
$orders = [];
$res = Sale\Order::getList(['filter' => $from ? ['>=DATE_INSERT' => $from] : [], 'select' => ['ID'], 'order' => ['ID' => 'DESC'], 'limit' => 300]);
while ($row = $res->fetch()) {
    if (!$o = Sale\Order::load((int)$row['ID'])) {
        continue;
    }
    $pc = $o->getPropertyCollection();
    $email = (string)($pc->getUserEmail()?->getValue() ?? '');
    $test = $orderTest($o);
    if ($test && !$showTest) {
        continue;
    }
    $pay = $ship = [];
    foreach ($o->getPaymentCollection() as $p) {
        $p->isInner() || $pay[] = $p->getPaymentSystemName();
    }
    foreach ($o->getShipmentCollection()->getNotSystemItems() as $s) {
        $ship[] = $s->getDeliveryName();
    }
    $cancel = $o->isCanceled();
    $new = !$cancel && $o->getField('STATUS_ID') === 'N';
    $orders[] = [
        'id' => $o->getId(), 'num' => $o->getField('ACCOUNT_NUMBER'), 'date' => $o->getDateInsert(), 'test' => $test, 'new' => $new,
        'name' => (string)($pc->getPayerName()?->getValue() ?? ''), 'phone' => (string)($pc->getPhone()?->getValue() ?? ''), 'email' => $email,
        'legal' => (int)$o->getPersonTypeId() === 2, 'price' => $o->getPrice(), 'delivery' => $o->getDeliveryPrice(), 'paid' => $o->isPaid(),
        'pay' => implode(', ', array_filter($pay)), 'ship' => implode(', ', array_filter($ship)), 'comment' => trim((string)$o->getField('USER_DESCRIPTION')),
        'status' => $cancel ? 'Отменён' : ($stNames[$o->getField('STATUS_ID')] ?? $o->getField('STATUS_ID')),
        'cls' => $cancel ? 'st-cancel' : ($new ? 'st-new' : ($o->getField('STATUS_ID') === 'F' ? 'st-done' : 'st-paid')),
    ];
}

// заявки
$ibId = bt_iblock('form_requests');
$sections = [];
$res = CIBlockSection::GetList([], ['IBLOCK_ID' => $ibId, 'CHECK_PERMISSIONS' => 'N'], false, ['ID', 'NAME']);
while ($s = $res->Fetch()) {
    $sections[$s['ID']] = $s['NAME'];
}
$leads = [];
$res = CIBlockElement::GetList(['ID' => 'DESC'], ['IBLOCK_ID' => $ibId, 'CHECK_PERMISSIONS' => 'N'] + ($from ? ['>=DATE_CREATE' => $from->toString()] : []), false, ['nTopCount' => 300],
    ['ID', 'DATE_CREATE', 'IBLOCK_SECTION_ID', 'PROPERTY_CLIENT_NAME', 'PROPERTY_PHONE', 'PROPERTY_EMAIL', 'PROPERTY_TOPIC', 'PROPERTY_MESSAGE', 'PROPERTY_PAGE', 'PROPERTY_STATUS', 'PROPERTY_USER_ID']);
while ($l = $res->Fetch()) {
    $email = (string)$l['PROPERTY_EMAIL_VALUE'];
    $test = $isTest($l['PROPERTY_USER_ID_VALUE'], $email, $l['DATE_CREATE'], $l['PROPERTY_CLIENT_NAME_VALUE']);
    if ($test && !$showTest) {
        continue;
    }
    $msg = $l['PROPERTY_MESSAGE_VALUE'];
    $status = (string)$l['PROPERTY_STATUS_VALUE'];
    $leads[] = [
        'id' => (int)$l['ID'], 'date' => $l['DATE_CREATE'], 'test' => $test, 'new' => $status === '' || $status === 'Новая', 'status' => $status ?: 'Новая',
        'form' => $sections[$l['IBLOCK_SECTION_ID']] ?? '', 'topic' => (string)$l['PROPERTY_TOPIC_VALUE'],
        'name' => (string)$l['PROPERTY_CLIENT_NAME_VALUE'], 'phone' => (string)$l['PROPERTY_PHONE_VALUE'], 'email' => $email,
        'msg' => trim(is_array($msg) ? (string)($msg['TEXT'] ?? '') : (string)$msg), 'page' => (string)$l['PROPERTY_PAGE_VALUE'],
    ];
}

// ждут обработки — за всё время, без тестовых
$waitOrders = 0;
$res = Sale\Order::getList(['filter' => ['=STATUS_ID' => 'N', '=CANCELED' => 'N', '>=DATE_INSERT' => DateTime::createFromTimestamp($launch)], 'select' => ['ID']]);
while ($row = $res->fetch()) {
    ($o = Sale\Order::load((int)$row['ID'])) && !$orderTest($o) && $waitOrders++;
}
$waitLeads = 0;
$res = CIBlockElement::GetList([], ['IBLOCK_ID' => $ibId, 'CHECK_PERMISSIONS' => 'N', ['LOGIC' => 'OR', ['PROPERTY_STATUS' => false], ['PROPERTY_STATUS_VALUE' => 'Новая']]],
    false, false, ['ID', 'DATE_CREATE', 'PROPERTY_EMAIL', 'PROPERTY_USER_ID', 'PROPERTY_CLIENT_NAME']);
while ($l = $res->Fetch()) {
    $isTest($l['PROPERTY_USER_ID_VALUE'], (string)$l['PROPERTY_EMAIL_VALUE'], $l['DATE_CREATE'], $l['PROPERTY_CLIENT_NAME_VALUE']) || $waitLeads++;
}

$admOrder = fn($id) => '/bitrix/admin/sale_order_view.php?ID=' . (int)$id . '&lang=ru';
$admLead = fn($id) => '/bitrix/admin/iblock_element_edit.php?IBLOCK_ID=' . (int)$ibId . '&type=forms&ID=' . (int)$id . '&lang=ru';
?>
<div class="wrap seor zz">
  <div class="pagehead"><h1 class="display h1"><?php $APPLICATION->ShowTitle(false) ?></h1>
    <p class="sub">Что пришло с сайта. Номер заказа или тема заявки открывает карточку в админке.</p></div>

  <div class="seor__sum">
    <div class="card<?= $waitOrders ? ' zz__alert' : '' ?>"><span class="muted">Заказы ждут обработки</span><b><?= $waitOrders ?></b><span class="muted">в статусе "Принят", за всё время</span></div>
    <div class="card<?= $waitLeads ? ' zz__alert' : '' ?>"><span class="muted">Заявки ждут обработки</span><b><?= $waitLeads ?></b><span class="muted">в статусе "Новая", за всё время</span></div>
    <div class="card"><span class="muted">Заказов за период</span><b><?= count($orders) ?></b><span class="muted">на <?= $rub(array_sum(array_column(array_filter($orders, fn($o) => $o['status'] !== 'Отменён'), 'price'))) ?></span></div>
    <div class="card"><span class="muted">Заявок за период</span><b><?= count($leads) ?></b><span class="muted"><?= $showTest ? 'вместе с тестовыми' : 'без тестовых' ?></span></div>
  </div>

  <div class="seor__tabs">
    <?php foreach (['7' => '7 дней', '30' => '30 дней', '90' => '90 дней', '0' => 'Всё время'] as $k => $t): ?>
      <a class="chipx"<?= $days === (int)$k ? ' aria-pressed="true"' : '' ?> href="<?= $e($url(['days' => $k])) ?>"><?= $e($t) ?></a>
    <?php endforeach ?>
    <a class="chipx"<?= $showTest ? ' aria-pressed="true"' : '' ?> href="<?= $e($url(['test' => $showTest ? 0 : 1])) ?>">Показать тестовые</a>
  </div>

  <div class="zz__hd"><h2 class="h3">Заказы</h2><a class="link" href="/bitrix/admin/sale_order.php?lang=ru" target="_blank">Все заказы в админке</a></div>
  <?php if (!$orders): ?><p class="seor__empty">За этот период заказов нет.</p><?php else: ?>
  <div class="seor__scroll"><table class="tbl zz__tbl">
    <thead><tr><th>Заказ</th><th>Покупатель</th><th>Сумма</th><th>Доставка и оплата</th><th>Статус</th></tr></thead>
    <tbody>
    <?php foreach ($orders as $o): ?>
      <tr<?= $o['test'] ? ' class="is-off"' : ($o['new'] ? ' class="zz__new"' : '') ?>>
        <td><b><a href="<?= $e($admOrder($o['id'])) ?>" target="_blank">№ <?= $e($o['num']) ?></a></b><span class="muted"><?= $dt($o['date']) ?></span><?php if ($o['test']): ?><span class="muted">тестовый</span><?php endif ?></td>
        <td><span><?= $e($o['name'] ?: '—') ?><?= $o['legal'] ? ', юрлицо' : '' ?></span><span><?= $tel($o['phone']) ?></span><span><?= $mail($o['email']) ?></span>
          <?php if ($o['comment'] !== ''): ?><span class="muted zz__msg"><?= $e(TruncateText($o['comment'], 200)) ?></span><?php endif ?></td>
        <td><b><?= $rub($o['price']) ?></b><?php if ($o['delivery'] > 0): ?><span class="muted">доставка <?= $rub($o['delivery']) ?></span><?php endif ?></td>
        <td><span><?= $e($o['ship'] ?: '—') ?></span><span class="muted"><?= $e($o['pay'] ?: '—') ?></span></td>
        <td><span class="status <?= $o['cls'] ?>"><?= $e($o['status']) ?></span><span class="muted zz__paid"><?= $o['paid'] ? 'оплачен' : 'не оплачен' ?></span></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
  <?php endif ?>

  <div class="zz__hd"><h2 class="h3">Заявки</h2><a class="link" href="/bitrix/admin/iblock_list_admin.php?IBLOCK_ID=<?= (int)$ibId ?>&amp;type=forms&amp;lang=ru" target="_blank">Все заявки в админке</a></div>
  <?php if (!$leads): ?><p class="seor__empty">За этот период заявок нет.</p><?php else: ?>
  <div class="seor__scroll"><table class="tbl zz__tbl">
    <thead><tr><th>Заявка</th><th>Контакт</th><th>Сообщение</th><th>Страница</th><th>Статус</th></tr></thead>
    <tbody>
    <?php foreach ($leads as $l): ?>
      <tr<?= $l['test'] ? ' class="is-off"' : ($l['new'] ? ' class="zz__new"' : '') ?>>
        <td><b><a href="<?= $e($admLead($l['id'])) ?>" target="_blank"><?= $e($l['form'] ?: ($l['topic'] ?: 'Заявка ' . $l['id'])) ?></a></b><span class="muted"><?= $dt($l['date']) ?></span><?php if ($l['test']): ?><span class="muted">тестовая</span><?php endif ?></td>
        <td><span><?= $e($l['name'] ?: '—') ?></span><span><?= $tel($l['phone']) ?></span><span><?= $mail($l['email']) ?></span></td>
        <td><?= $l['msg'] !== '' ? '<span class="zz__msg">' . nl2br($e(TruncateText($l['msg'], 300))) . '</span>' : '<span class="muted">без сообщения</span>' ?><?php if ($l['topic'] !== '' && $l['topic'] !== $l['form']): ?><span class="muted"><?= $e($l['topic']) ?></span><?php endif ?></td>
        <td><?= $l['page'] !== '' ? '<a href="' . $e($l['page']) . '" target="_blank">' . $e($l['page']) . '</a>' : '—' ?></td>
        <td><span class="status <?= $l['new'] ? 'st-new' : ($l['status'] === 'Закрыта' ? 'st-done' : 'st-paid') ?>"><?= $e($l['status']) ?></span></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
  <?php endif ?>
</div>
