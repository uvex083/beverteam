<?php if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();
/** @var array $arResult */

$e = fn($s) => htmlspecialcharsbx((string)$s);
$kind = $arResult['PROPERTIES']['KIND']['VALUE_XML_ID'] ?? 'article';
$cat = bt_blog_rubrics()[(int)$arResult['IBLOCK_SECTION_ID']]['name'] ?? (($arResult['PROPERTIES']['RUBRIC']['~VALUE'] ?? '') ?: ($kind === 'news' ? 'Новости' : 'Статьи'));
$tags = bt_tags_split((string)($arResult['~TAGS'] ?? ''));
$min = (int)($arResult['PROPERTIES']['READ_TIME']['VALUE'] ?? 0);
$date = $arResult['ACTIVE_FROM'] ?: $arResult['DATE_CREATE'];
$iso = $date ? date('Y-m-d', MakeTimeStamp($date)) : '';
$toc = [];
$body = preg_replace_callback('~<(h[2-4])([^>]*)>(.*?)</\1>~si', function ($m) use (&$toc) {
    $id = 'h' . (count($toc) + 1);
    $toc[] = [$id, trim(strip_tags($m[3])), strtolower($m[1]) === 'h2' ? 2 : 3];
    return '<' . $m[1] . ' id="' . $id . '"' . $m[2] . '>' . $m[3] . '</' . $m[1] . '>';
}, (string)$arResult['~DETAIL_TEXT']);
$body = preg_replace_callback('~<img\b([^>]*?)\ssrc="(/upload/[^"]+\.(?:jpe?g|png))"([^>]*)>~i', function ($m) {
    $src = bt_img(bt_upload_file_id($m[2]), 1200, 2400) ?: $m[2];
    $attrs = $m[1] . $m[3];
    return '<img' . $m[1] . ' src="' . $src . '"' . $m[3] . (str_contains($attrs, 'loading=') ? '' : ' loading="lazy"') . (str_contains($attrs, 'decoding=') ? '' : ' decoding="async"') . '>';
}, $body);
$body = preg_replace(['~<table\b~i', '~</table>~i'], ['<div class="tbl"><table', '</table></div>'], $body);
$prods = array_values(array_filter(array_map(fn($id) => bt_product((string)$id), (array)($arResult['PROPERTIES']['PRODUCTS']['VALUE'] ?? []))));
// карточка-ссылка для подборок в статье: без корзины, вся ведёт в товар
$mini = fn($p) => '<article class="pc pc--mini" data-pc="' . $e($p['id']) . '"><a class="pc__lnk" href="' . $e($p['url']) . '">'
    . '<span class="pc__ph' . (!empty($p['card']) ? ' pc__ph--full' : '') . '">' . ($p['img'] ? '<img src="' . $e($p['card'] ?? $p['img']) . '" alt="" loading="lazy" decoding="async">' : '') . '</span>'
    . '<span class="pc__t"><span>' . $e($p['n']) . '</span></span><span class="pc__pr">' . (!empty($p['old']) ? '<span class="price--old">' . bt_fmt($p['old']) . '</span>' : '')
    . '<span class="price">' . ($p['p'] ? bt_fmt($p['p']) : 'По запросу') . (!empty($p['unit']) ? '<s>' . $e($p['unit']) . '</s>' : (!empty($p['bulk']) ? '<s>за кг</s>' : '')) . '</span></span></a></article>';
// товары внутри текста перед подзаголовком из поля статьи; подзаголовок не нашёлся, блок внизу, как раньше
$inline = false;
$before = trim((string)($arResult['PROPERTIES']['PRODUCTS_BEFORE']['~VALUE'] ?? ''));
if ($prods && $before !== '') {
    $norm = fn($s) => mb_strtolower(trim(preg_replace('~[\s\x{00A0}]+~u', ' ', html_entity_decode(strip_tags((string)$s)))));
    $title = trim((string)($arResult['PROPERTIES']['PRODUCTS_TITLE']['~VALUE'] ?? '')) ?: 'Товары из статьи';
    $body = preg_replace_callback('~<h2\b[^>]*>(.*?)</h2>~si', function ($m) use (&$inline, $norm, $before, $prods, $title, $e, $mini) {
        if ($inline || $norm($m[1]) !== $norm($before)) {
            return $m[0];
        }
        $inline = true;
        return '<section class="post__inprods" aria-label="' . $e($title) . '"><div class="display h3 th th3">' . $e($title) . '</div>'
            . '<p class="post__inprods-sub">Доставка по Екатеринбургу и по России через СДЭК</p>'
            . '<div class="grid g3' . (count($prods) < 3 ? ' is-' . count($prods) : '') . '">' . implode('', array_map($mini, array_slice($prods, 0, 3))) . '</div></section>' . $m[0];
    }, $body);
}
if ($prods && !$inline) {
    $toc[] = ['prods', 'Товары из статьи', 2];
}
$tree = [];
foreach ($toc as [$id, $t, $lv]) {
    if ($lv === 3 && $tree) {
        $tree[count($tree) - 1]['sub'][] = [$id, $t];
    } else {
        $tree[] = ['id' => $id, 't' => $t, 'sub' => []];
    }
}
$promo = bt_journal_promo((int)$arResult['IBLOCK_SECTION_ID']);
// без оглавления справа товар статьи: привязанный или первый по ссылке из текста
$side = count($tree) < 2 && !$inline ? ($prods[0] ?? null) : null;
if (count($tree) < 2 && !$side && !$inline && preg_match('~href="(?:https?://(?:www\.)?beverteam\.ru)?(/catalog/product/[^/"?#]+/)~i', $body, $pm)) {
    foreach (bt_catalog_data() as $list) {
        foreach ($list as $m) {
            if (($m['url'] ?? '') === $pm[1]) {
                $side = $m;
                break 2;
            }
        }
    }
}
$pic = bt_img($arResult['DETAIL_PICTURE']['ID'] ?? ($arResult['PREVIEW_PICTURE']['ID'] ?? 0), 1600, 1600);
?>
<article class="post" style="margin-top:22px" itemscope itemtype="https://schema.org/<?= $kind === 'news' ? 'NewsArticle' : 'Article' ?>">
  <div>
    <meta itemprop="datePublished" content="<?= $e($iso) ?>"><meta itemprop="articleSection" content="<?= $e($cat) ?>">
    <?php $host = (\CMain::IsHTTPS() ? 'https://' : 'http://') . SITE_SERVER_NAME; $co = bt_contacts(); $mod = $arResult['TIMESTAMP_X'] ?? ''; ?>
    <?php if ($mod): ?><meta itemprop="dateModified" content="<?= $e(date('Y-m-d', MakeTimeStamp($mod))) ?>"><?php endif ?>
    <link itemprop="mainEntityOfPage" href="<?= $e($host . $arResult['~DETAIL_PAGE_URL']) ?>">
    <?php if ($pic): ?><link itemprop="image" href="<?= $e($host . $pic) ?>"><?php endif ?>
    <?php /* у организации Яндекс требует адрес и телефон; без автора-специалиста автор — компания */
    $author = bt_experts()[(int)($arResult['PROPERTIES']['AUTHOR']['VALUE'] ?? 0)] ?? null; ?>
    <?php if ($author): ?><div hidden itemprop="author" itemscope itemtype="https://schema.org/Person"<?= $author['url'] ? ' itemid="' . $e($host . $author['url']) . '#person"' : '' ?>>
      <meta itemprop="name" content="<?= $e($author['name']) ?>"><?php if ($author['job'] !== ''): ?><meta itemprop="jobTitle" content="<?= $e($author['job']) ?>"><?php endif ?><?php if ($author['url']): ?><link itemprop="url" href="<?= $e($host . $author['url']) ?>"><?php endif ?>
    </div><?php endif ?>
    <div hidden itemprop="<?= $author ? 'publisher' : 'author publisher' ?>" itemscope itemtype="https://schema.org/Organization" itemid="https://beverteam.ru/#org">
      <meta itemprop="name" content="BEVERTEAM"><link itemprop="url" href="<?= $e($host) ?>/">
      <link itemprop="logo" href="<?= $e($host) ?>/local/templates/beverteam/images/og-logo.png">
      <meta itemprop="telephone" content="<?= $e($co['phone1'] ?? '') ?>">
      <div itemprop="address" itemscope itemtype="https://schema.org/PostalAddress"><meta itemprop="postalCode" content="<?= $e($co['zip'] ?? '') ?>"><meta itemprop="addressLocality" content="<?= $e($co['city'] ?? '') ?>"><meta itemprop="streetAddress" content="<?= $e($co['street'] ?? '') ?>"></div>
    </div>
    <?php if (($arResult['PROPERTIES']['REVIEW']['VALUE_XML_ID'] ?? '') === 'draft'): ?><div class="post__draft">Черновик — статья на вычитке, факты и фото ещё уточняются</div><?php endif ?>
    <h1 class="display h1" itemprop="headline"><?= $e($arResult['~NAME']) ?></h1>
    <div class="post__meta">
      <span class="tag"><?= $e($cat) ?></span>
      <?php if ($iso): ?><time datetime="<?= $e($iso) ?>"><?= bt_date_ru($iso) ?></time><?php endif ?>
      <?php if ($min): ?><span>·</span><span><?= $min ?> мин чтения</span><?php endif ?>
      <span>·</span><?php if ($author): ?><span class="post__author"><?= $author['url'] ? '<a href="' . $e($author['url']) . '">' . $e($author['name']) . '</a>' : $e($author['name']) ?><?= $author['job'] !== '' ? ', ' . $e(mb_strtolower(mb_substr($author['job'], 0, 1)) . mb_substr($author['job'], 1)) : '' ?></span><?php else: ?><span>BEVERTEAM</span><?php endif ?>
    </div>
    <?php if ($pic): ?><figure class="post__ph"><img src="<?= $e($pic) ?>" alt="<?= $e($arResult['~NAME']) ?>"></figure><?php endif ?>
    <div class="post__body" itemprop="articleBody"><?= $body ?></div>
    <?php $dup = $side && count($prods) === 1 ? ' is-dup' : ''; ?>
    <?php if ($prods && !$inline): ?>
    <section class="post__prods<?= $dup ?>" id="prods" aria-labelledby="prodsT">
      <div class="display h3 th th3" id="prodsT">Товары из статьи</div>
      <div class="grid g3"><?php foreach ($prods as $m) echo bt_card($m) ?></div>
    </section>
    <?php endif ?>
    <?php if ($tags): ?><div class="jtags jtags--post"><?php foreach ($tags as $t): ?><a href="<?= $e(bt_tag_url($t)) ?>">#<?= $e($t) ?></a><?php endforeach ?><meta itemprop="keywords" content="<?= $e(implode(', ', $tags)) ?>"></div><?php endif ?>
    <div class="row" style="margin-top:32px;gap:12px">
      <a class="btn" href="/catalog/kofe/">Выбрать зерно</a>
      <a class="btn btn--line" href="/podbor-kofe/">Подобрать кофе за минуту</a>
    </div>
  </div>
  <?php if (count($tree) >= 2 || $promo || $side): ?>
  <aside>
    <div class="post__side">
      <?php if (count($tree) >= 2): ?>
      <nav class="post__toc" aria-label="Содержание" data-min="<?= $min ?>">
        <div class="post__toc-hd"><b>В статье</b><span class="post__toc-pct"></span></div>
        <span class="post__toc-bar"><i></i></span>
        <ol>
          <?php foreach ($tree as $n => $h): ?>
          <li<?= $h['sub'] ? ' class="has-sub"' : '' ?>><a href="#<?= $h['id'] ?>"><span class="post__toc-n"><?= sprintf('%02d', $n + 1) ?></span><span><?= $e($h['t']) ?></span></a>
            <?php if ($h['sub']): ?><div class="post__toc-sub"><?php foreach ($h['sub'] as [$id, $t]): ?><a href="#<?= $id ?>"><?= $e($t) ?></a><?php endforeach ?></div><?php endif ?></li>
          <?php endforeach ?>
        </ol>
      </nav>
      <?php endif ?>
      <?php if ($side): ?>
      <div class="post__card<?= $dup ?>"><?= $mini($side) ?></div>
      <?php elseif ($promo): ?>
      <a class="post__promo" href="<?= $e($promo['link']) ?>">
        <?php if ($promo['img']): ?><img src="<?= $e($promo['img']) ?>" alt="" width="52" height="52" loading="lazy"><?php endif ?>
        <span><b><?= $e($promo['title']) ?></b><?php if ($promo['text'] !== ''): ?><span><?= $e($promo['text']) ?></span><?php endif ?><em><?= $e($promo['btn']) ?> →</em></span>
      </a>
      <?php endif ?>
    </div>
  </aside>
  <?php endif ?>
</article>
