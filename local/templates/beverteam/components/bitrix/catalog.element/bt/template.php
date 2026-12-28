<?php if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) die();
/** @var array $arResult */
/** @global CMain $APPLICATION */
use Bitrix\Main\Web\Json;

$m = $arResult['BT'];
$e = fn($s) => htmlspecialcharsbx((string)$s);
$name = $arResult['~NAME'];
$h1 = htmlspecialchars_decode((string)$arResult['IPROPERTY_VALUES']['ELEMENT_PAGE_TITLE'], ENT_QUOTES) ?: $name; // H1 из SEO-настроек товара приходит экранированным
$photos = $arResult['BT_PHOTOS'];
$bulk = $m['bulk'] ?? null;
$unit = 'шт';
$first = $bulk ? $bulk[0]['p'] : ($m['p'] ?? 0);
$section = $arResult['BT_SECTION'];
$reviews = $arResult['BT_REVIEWS'];
$revN = count($reviews);
$hasDesc = trim($arResult['~DETAIL_TEXT']) !== '';
$hasTech = $arResult['BT_SPECS'] || $arResult['BT_TECH'];
$tab1 = $hasDesc || !$hasTech ? 'desc' : 'tech';
$co = bt_contacts();
$back = $section['SECTION_PAGE_URL'] ?? '/catalog/';
?>
  <div class="pline"></div>
  <div class="prod" itemscope itemtype="https://schema.org/Product">
    <meta itemprop="name" content="<?= $e($name) ?>">
    <meta itemprop="description" content="<?= $e(TruncateText(trim(preg_replace('/\s+/u', ' ', strip_tags(($arResult['~PREVIEW_TEXT'] ?? '') ?: ($arResult['~DETAIL_TEXT'] ?? '')))) ?: $name, 300)) ?>">
    <meta itemprop="sku" content="<?= $e($arResult['CODE']) ?>"><?php if ($arResult['BT_BRAND']): ?><div itemprop="brand" itemscope itemtype="https://schema.org/Brand"><meta itemprop="name" content="<?= $arResult['BT_BRAND'] ?>"></div><?php endif ?>
    <?php if ($revN): ?><div itemprop="aggregateRating" itemscope itemtype="https://schema.org/AggregateRating"><meta itemprop="ratingValue" content="<?= round(array_sum(array_column($reviews, 'r')) / $revN, 1) ?>"><meta itemprop="reviewCount" content="<?= $revN ?>"><meta itemprop="bestRating" content="5"></div>
    <?php foreach ($reviews as $rv): ?><div itemprop="review" itemscope itemtype="https://schema.org/Review"><div itemprop="author" itemscope itemtype="https://schema.org/Person"><meta itemprop="name" content="<?= $e($rv['a']) ?>"></div><meta itemprop="datePublished" content="<?= $e($rv['d']) ?>"><div itemprop="reviewRating" itemscope itemtype="https://schema.org/Rating"><meta itemprop="ratingValue" content="<?= $rv['r'] ?>"><meta itemprop="bestRating" content="5"></div><meta itemprop="reviewBody" content="<?= $e($rv['t']) ?>"></div><?php endforeach; endif ?>
    <div class="gal<?= $photos ? '' : ' gal--empty' ?><?= $arResult['BT_OWN_PHOTOS'] ? ' gal--full' : '' ?>">
      <div class="gal__side">
        <button class="gal__ar" id="thUp" type="button" aria-label="Предыдущие фото"<?= count($photos) > 1 ? '' : ' style="visibility:hidden"' ?>><svg viewBox="0 0 24 24"><path d="m5 15 7-7 7 7"/></svg></button>
        <div class="swiper gal__thumbs" id="thumbs"><div class="swiper-wrapper">
          <?php foreach ($photos as $i => $ph): ?><div class="swiper-slide" role="button" tabindex="0" aria-label="Фото <?= $i + 1 ?> из <?= count($photos) ?>"><span><img src="<?= $ph['th'] ?>" alt="" loading="lazy" width="58" height="58"></span></div><?php endforeach ?>
        </div></div>
        <button class="gal__ar" id="thDn" type="button" aria-label="Следующие фото"<?= count($photos) > 1 ? '' : ' style="visibility:hidden"' ?>><svg viewBox="0 0 24 24"><path d="m5 9 7 7 7-7"/></svg></button>
      </div>
      <div class="gal__main">
        <div class="gal__badges"><?php foreach ($m['badges'] ?? [] as $b) echo bt_badge($b) ?><?php if ($arResult['BT_Q']): ?><span class="badge badge--dark">Q <?= $e($arResult['BT_Q']) ?></span><?php endif ?></div>
        <div class="swiper gal__big" id="galBig"><div class="swiper-wrapper">
          <?php foreach ($photos as $i => $ph): ?><div class="swiper-slide"><img src="<?= $ph['big'] ?>" data-full="<?= $ph['full'] ?>" alt="<?= $e($name) ?> — фото <?= $i + 1 ?>"<?= $i ? ' loading="lazy" decoding="async"' : ' itemprop="image" fetchpriority="high"' ?>></div><?php endforeach ?>
          <?php if (!$photos): ?><div class="swiper-slide"><img src="<?= BT_NO_PHOTO ?>" alt="<?= $e($name) ?> — фото в обработке" width="480" height="340" style="cursor:default"></div><?php endif ?>
        </div></div>
        <span class="gal__n" id="galN"><?= $photos ? '1 / ' . count($photos) : '' ?></span>
      </div>
    </div>
    <div class="pinfo">
      <div class="pkick"><?php if ($section): ?><span class="mono muted"><?= $e($section['~NAME']) ?></span><?php endif ?><span class="bb__st">В наличии</span></div>
      <h1 class="display h1"><?= $e($h1) ?></h1>
      <div class="pmeta">
        <a href="#reviews" id="rTop" class="row" style="gap:8px;text-decoration:none"></a>
      </div>
      <div class="buy bb" itemprop="offers" itemscope itemtype="https://schema.org/Offer">
        <meta itemprop="price" content="<?= $first ?>"><meta itemprop="priceCurrency" content="RUB"><link itemprop="availability" href="https://schema.org/InStock">
        <div id="pPacks"></div>
        <div class="bb__price"><b class="bb__sum" id="pTotal"><?= $first ? bt_fmt($first) : 'По запросу' ?></b><?php if (!empty($m['old'])): ?> <span class="price--old"><?= bt_fmt($m['old']) ?></span><?php endif ?><div class="bb__per" id="pPer"><?= $bulk ? bt_fmt($first) . ' за кг<b>&nbsp;</b>' : 'за 1 шт' ?></div></div>
        <div class="bb__grid">
          <div class="bb__main" id="pAdd" aria-live="polite"></div>
        <div class="bb__ic">
          <div class="share">
            <button id="bShare" title="Поделиться" aria-label="Поделиться" aria-haspopup="menu" aria-expanded="false"><span id="iShare"><?= bt_icon('share') ?></span></button>
            <div class="share__m" id="shareMenu" role="menu" hidden>
              <a href="#" role="menuitem" data-share="copy"><?= bt_icon('doc') ?>Скопировать ссылку</a>
              <a href="#" role="menuitem" data-share="tg" target="_blank" rel="noopener"><?= bt_icon('tg') ?>Telegram</a>
              <a href="#" role="menuitem" data-share="wa" target="_blank" rel="noopener"><?= bt_icon('wa') ?>WhatsApp</a>
              <a href="#" role="menuitem" data-share="vk" target="_blank" rel="noopener"><?= bt_icon('vk') ?>ВКонтакте</a>
            </div>
          </div>
          <button id="bCmp" aria-pressed="false" title="Сравнить" aria-label="Сравнить"><span id="iCmp"><?= bt_icon('compare') ?></span></button>
          <button id="bFav" aria-pressed="false" title="В избранное" aria-label="В избранное"><span id="iFav"><?= bt_icon('heart') ?></span></button>
          </div>
          <div class="bb__sub"><span class="bb__st is-in" id="pSt" hidden>В корзине</span><button class="bb__one" type="button" data-lead="Купить в один клик" data-product="<?= $e($name) ?>">Купить в 1 клик</button></div>
        </div>
        <div class="dship" id="dship"></div>
      </div>
      <?php if ($bulk): ?>
      <details class="tiers__wrap" open>
        <summary>Оптовые цены и выгода</summary>
        <table class="tiers" id="tiers">
          <thead><tr><th>Количество</th><th>Цена за кг</th><th>Выгода</th></tr></thead>
          <tbody>
          <?php foreach ($bulk as $i => $t): $pct = $t['p'] < $first ? (int)round((1 - $t['p'] / $first) * 100) : 0; ?>
            <tr data-min="<?= $t['kg'] ?>"<?= $i ? '' : ' class="on"' ?>><td>от <?= $t['kg'] ?> кг</td><td><?= bt_fmt($t['p']) ?></td><td<?= $pct ? ' class="sv"' : '' ?>><?= $pct ? '−' . $pct . '%' : '—' ?></td></tr>
          <?php endforeach ?>
          </tbody>
        </table>
      </details>
      <?php endif ?>
      <?php if ($arResult['BT_NOTES']): ?>
        <p class="notes" style="margin:22px 0 0;font-size:16px;max-width:54ch;display:flex;flex-wrap:wrap;align-items:center;gap:6px">Во вкусе: <?= implode('', array_map(fn($n) => '<i>' . $e(trim($n)) . '</i>', explode(',', $arResult['BT_NOTES']))) ?></p>
      <?php elseif (!empty($m['par'])): ?>
        <p class="notes" style="margin:22px 0 0;font-size:16px;max-width:54ch;display:block"><?= $e($m['par']) ?></p>
      <?php endif ?>
      <div class="ship" style="margin-top:20px">
        <div>Доставка по всей России через СДЭК, 2–7 дней, тариф считается при оформлении</div>
        <div>По Екатеринбургу курьером от 350 ₽, бесплатно от 3 000 ₽</div>
        <div>Самовывоз: <?= $e($co['street'] ?? '') ?>, <?= $e(mb_strtolower($co['hours'] ?? '')) ?>, обычно в день заказа</div>
      </div>
    </div>
  </div>

  <div class="tabsblock">
    <div class="tabs" id="ptabs">
      <?php if ($tab1 === 'desc'): ?><button aria-selected="true" data-p="desc">Описание</button><?php endif ?>
      <?php if ($hasTech): ?><button aria-selected="<?= $tab1 === 'tech' ? 'true' : 'false' ?>" data-p="tech">Характеристики</button><?php endif ?>
      <?php if ($arResult['BT_BREW']): ?><button aria-selected="false" data-p="brew"><?= $arResult['PROPERTIES']['HOW_TO_USE']['VALUE'] ? 'Как использовать' : 'Как готовить' ?></button><?php endif ?>
      <?php if ($arResult['BT_STORE']): ?><button aria-selected="false" data-p="store"><?= $arResult['BT_STORE_T'] ?></button><?php endif ?>
      <button aria-selected="false" data-p="rev" id="tabRev">Отзывы<?= $revN ? ' (' . $revN . ')' : '' ?></button>
      <button aria-selected="false" data-p="deliv">Доставка</button>
    </div>
    <?php if ($tab1 === 'desc'): ?>
    <div class="pane prose" data-pane="desc">
      <?php if ($hasDesc): ?><div class="post__body pdesc"><?= bt_seo_html($arResult['~DETAIL_TEXT']) ?></div><?php endif ?>
    </div>
    <?php endif ?>
    <?php if ($hasTech): ?>
    <div class="pane prose" data-pane="tech"<?= $tab1 === 'tech' ? '' : ' hidden' ?>>
      <?php if ($arResult['BT_SPECS']): ?>
      <div class="pspecs"><div class="pspecs__grid">
        <?php foreach ($arResult['BT_SPECS'] as $label => $v): ?><div><span><?= $label ?></span><b><?= $e($v) ?></b></div><?php endforeach ?>
      </div></div>
      <?php else: ?><div class="post__body pdesc"><?= bt_br_list($arResult['BT_TECH']) ?></div><?php endif ?>
    </div>
    <?php endif ?>
    <?php if ($arResult['BT_BREW']): ?><div class="pane prose" data-pane="brew" hidden><div class="post__body pdesc"><?= bt_br_list($arResult['BT_BREW']) ?></div></div><?php endif ?>
    <?php if ($arResult['BT_STORE']): ?><div class="pane prose" data-pane="store" hidden><div class="post__body pdesc"><?= bt_br_list($arResult['BT_STORE']) ?></div></div><?php endif ?>
    <div class="pane" data-pane="rev" hidden id="reviews">
      <div class="rating" id="rating"></div>
      <div id="revList"><?php if (!$revN): ?><a class="rev-empty" href="#revform"><?= bt_icon('star') ?><span><b>Отзывов пока нет — станьте первым!</b>Расскажите, как вам <?= $e($name) ?>: оценка и пара слов помогут другим покупателям.</span></a><?php endif ?></div>
      <div class="card" id="revform" style="margin-top:18px;scroll-margin-top:130px">
        <div class="h3 th th3" style="margin-bottom:6px">Оставить отзыв</div>
        <p class="muted" style="margin:0 0 18px;font-size:14px">Отзывы публикуем после проверки заказа: пишут только те, кто покупал. Фото помогают другим покупателям.</p>
        <?= bt_review_form(['product' => (int)$arResult['ID'], 'placeholder' => 'Как раскрылся вкус, какой помол выставили, с молоком или без']) ?>
      </div>
    </div>
    <div class="pane prose" data-pane="deliv" hidden>
      <ul><li>По Екатеринбургу курьером в течение 2 рабочих дней, от 350 ₽, бесплатно при заказе от 3 000 ₽.</li><li>По России через СДЭК, 2–7 дней, стоимость считается при оформлении заказа.</li><li>Самовывоз: <?= $e($co['street'] ?? '') ?>, бесплатно, обычно в день заказа. Перед приездом позвоните.</li><li>Оплата онлайн или по счёту, при получении курьеру по Екатеринбургу и при самовывозе.</li></ul>
      <p><a href="/oplata-i-dostavka/">Полные условия оплаты и доставки</a></p>
    </div>
  </div>

  <?php if ($arResult['BT_REC']): ?>
  <section class="sec">
    <div class="row between" style="margin-bottom:22px"><div class="display h2 th th2">Рекомендуем к нему</div><a class="link" href="<?= $e($back) ?>">Весь раздел →</a></div>
    <div class="grid g4" id="rec"><?php foreach ($arResult['BT_REC'] as $r) { echo bt_nomicro(bt_card($r)); } ?></div>
  </section>
  <?php endif ?>
<script>window.BT_PAGE=<?= Json::encode(['id' => (string)$arResult['ID'], 'name' => $name, 'unit' => $unit, 'photos' => count($photos), 'reviews' => $reviews]) ?>;</script>
<?php include __DIR__ . '/script.php';
