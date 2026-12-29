<?php defined("SYSPATH") or die("No direct script access.");
/**
 * Gallery - a web based photo album viewer and editor
 * Copyright (C) 2000-2013 Bharat Mediratta
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or (at
 * your option) any later version.
 *
 * This program is distributed in the hope that it will be useful, but
 * WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the GNU
 * General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin Street - Fifth Floor, Boston, MA  02110-1301, USA.
 */
class slideshow_Core {
  /** True if the album has photos or movies of its own that the active user may see. */
  public static function has_photos($album) {
    return $album && $album->loaded() && $album->is_album() &&
      $album->viewable()->children_count([["type", "!=", "album"]]) > 0;
  }

  /**
   * One entry per photo or movie in the album that the active user may see, in the album's sort
   * order, for the slideshow script:
   *   id, t: title (plain text), d: description (purified HTML, "" if it only repeats the title),
   *   u: the item's page, th: thumbnail [url, width, height], r: resize [url, width, height],
   *   f: full size [url, width, height] if the user may see it, m: 1 for a movie,
   *   v: for a movie the user may see in full, the movie [url, width, height].
   */
  public static function items($album) {
    $data = [];
    foreach ($album->viewable()->children(null, null, [["type", "!=", "album"]]) as $child) {
      $entry = [
        "id" => (int)$child->id,
        "t" => (string)$child->title,
        "d" => self::_description($child),
        "u" => $child->url(),
        "th" => [$child->thumb_url(), (int)$child->thumb_width, (int)$child->thumb_height],
      ];
      if ($child->is_photo()) {
        $entry["r"] = [$child->resize_url(), (int)$child->resize_width, (int)$child->resize_height];
        if (access::can("view_full", $child)) {
          $entry["f"] = [$child->file_url(), (int)$child->width, (int)$child->height];
        }
      } else {
        // A movie plays in the slideshow if the user may see the file (like a full-size photo,
        // it is served only with view_full); otherwise its thumbnail links to its own page.
        $entry["m"] = 1;
        $entry["r"] = $entry["th"];
        if (access::can("view_full", $child)) {
          $entry["v"] = [$child->file_url(), (int)$child->width, (int)$child->height];
        }
      }
      $data[] = $entry;
    }
    return $data;
  }

  private static function _description($child) {
    $description = trim((string)$child->description);
    if ($description === "" || strcasecmp($description, trim((string)$child->title)) == 0) {
      return "";
    }
    return (string)nl2br(html::purify($description));
  }
}
