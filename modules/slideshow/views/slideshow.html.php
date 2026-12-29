<?php defined("SYSPATH") or die("No direct script access.") ?>
<!DOCTYPE html>
<html lang="<?= html::clean_attribute(str_replace("_", "-", Gallery_I18n::instance()->locale())) ?>" dir="<?= html::clean_attribute(locales::is_rtl() ? "rtl" : "ltr") ?>">
  <head>
    <meta http-equiv="content-type" content="text/html; charset=UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title><?= t("Slideshow: %title", ["title" => html::purify($album->title)]) ?></title>
    <link rel="stylesheet" type="text/css" href="<?= url::file("modules/slideshow/css/slideshow.css") ?>" />
  </head>
  <body class="g-slideshow-body">
    <div id="g-slideshow">
      <div id="g-slideshow-top">
        <a id="g-slideshow-close" href="<?= url::site($album->relative_url()) ?>"
           title="<?= t("Close the slideshow (Esc)")->for_html_attr() ?>">&times;</a>
        <h1 id="g-slideshow-album"><?= html::purify($album->title) ?></h1>
      </div>

      <div id="g-slideshow-stage">
        <a id="g-slideshow-link" href="<?= url::site($album->relative_url()) ?>">
          <img id="g-slideshow-img" src="<?= html::clean_attribute($items[$start]["r"][0]) ?>"
               alt="<?= html::clean_attribute($items[$start]["t"]) ?>" />
        </a>
        <video id="g-slideshow-video" class="g-slideshow-hidden" controls="controls"
               playsinline="playsinline" preload="metadata"></video>
        <span id="g-slideshow-movie" class="g-slideshow-hidden"><?= t("Play video") ?></span>
        <button type="button" id="g-slideshow-prev-area" class="g-slideshow-area"
                title="<?= t("Previous photo")->for_html_attr() ?>">&lsaquo;</button>
        <button type="button" id="g-slideshow-next-area" class="g-slideshow-area"
                title="<?= t("Next photo")->for_html_attr() ?>">&rsaquo;</button>
      </div>

      <div id="g-slideshow-bar">
        <div class="g-slideshow-tools g-slideshow-left">
          <button type="button" id="g-slideshow-play"
                  title="<?= t("Start slideshow (space)")->for_html_attr() ?>"
                  data-play="<?= t("Start slideshow (space)")->for_html_attr() ?>"
                  data-pause="<?= t("Pause slideshow (space)")->for_html_attr() ?>">&#9654;</button>
          <select id="g-slideshow-delay" title="<?= t("Seconds per photo")->for_html_attr() ?>">
            <option value="3">3 s</option>
            <option value="5" selected="selected">5 s</option>
            <option value="8">8 s</option>
            <option value="12">12 s</option>
            <option value="20">20 s</option>
          </select>
          <select id="g-slideshow-order" title="<?= t("Order")->for_html_attr() ?>">
            <option value="1"><?= t("Forward") ?></option>
            <option value="-1"><?= t("Backward") ?></option>
            <option value="0"><?= t("Random") ?></option>
          </select>
        </div>
        <div class="g-slideshow-tools g-slideshow-right">
          <span id="g-slideshow-count"></span>
          <button type="button" id="g-slideshow-size" class="g-slideshow-hidden"
                  data-full="<?= t("Larger: full size, fitted to the window")->for_html_attr() ?>"
                  data-fit="<?= t("Smaller: normal size")->for_html_attr() ?>"
                  title="<?= t("Larger: full size, fitted to the window")->for_html_attr() ?>">&#10530;</button>
          <a id="g-slideshow-details" href="<?= url::site($album->relative_url()) ?>"
             title="<?= t("This photo's own page: details, comments, full size")->for_html_attr() ?>">i</a>
          <button type="button" id="g-slideshow-prev"
                  title="<?= t("Previous photo (left arrow)")->for_html_attr() ?>">&#9664;</button>
          <button type="button" id="g-slideshow-next"
                  title="<?= t("Next photo (right arrow)")->for_html_attr() ?>">&#9654;</button>
        </div>
        <div id="g-slideshow-caption">
          <div id="g-slideshow-title"></div>
          <div id="g-slideshow-desc"></div>
        </div>
      </div>

      <div id="g-slideshow-thumbs" role="list"></div>
      <noscript>
        <p id="g-slideshow-noscript"><?= t("The slideshow needs JavaScript.") ?></p>
      </noscript>
    </div>
    <script type="text/javascript">
      var G_SLIDESHOW = {
        items: <?= json_encode($items, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
        start: <?= json_encode((int)$start) ?>,
        albumUrl: <?= json_encode(url::site($album->relative_url()), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?>,
        msgOf: <?= t("%n of %count", ["n" => "{n}", "count" => "{count}"])->for_js() ?>
      };
    </script>
    <script type="text/javascript" src="<?= url::file("modules/slideshow/js/slideshow.js") ?>"></script>
  </body>
</html>
