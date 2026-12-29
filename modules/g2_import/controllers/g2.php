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
class G2_Controller extends Controller {
  /**
   * Redirect Gallery 2 urls to their appropriate matching Gallery 3 url.
   *
   * We use mod_rewrite to create this path, so Gallery2 urls like this:
   *   /gallery2/v/Family/Wedding.jpg.html
   *   /gallery2/main.php?g2_view=core.ShowItem&g2_itemId=1234
   *
   * Show up here like this:
   *   /g2/map?path=v/Family/Wedding.jpg.html
   *   /g2/map?g2_view=core.ShowItem&g2_itemId=1931
   */
  public function map() {
    $input = Input::instance();
    $path = $input->get("path");
    $id = $input->get("g2_itemId");
    $view = $input->get("g2_view");

    // Tags did not have mappings created, so we need to catch them first. However, if a g2_itemId was
    // passed, we'll want to show lookup the mapping anyway
    if (($path && str_starts_with($path, "tag/")) || $view == "tags.VirtualAlbum") {
      if (str_starts_with($path, "tag/")) {
        $tag_name = substr($path, 4);
      }
      if ($view == "tags.VirtualAlbum") {
        $tag_name = $input->get("g2_tagName");
      }

      // Look the tag up here and go straight to its page.  A redirect to tag_name/<name> fails
      // for a name with a space in it when mod_rewrite is on (Apache 2.4.60+ refuses a rewritten
      // query string with a space in it), and Gallery 2 wrote a space in a keyword link as "+".
      $tag_name = trim((string) $tag_name);
      $words = trim(str_replace("+", " ", $tag_name));
      $tag = ORM::factory("tag")
        ->where("name", "IN", array_values(array_unique([$tag_name, $words])))
        ->find();

      if (!$id) {
        if ($tag->loaded()) {
          url::redirect($tag->abs_url(), 301);
        }
        // g2_import splits a keyword without commas or semicolons at its spaces, so a keyword
        // of several words has no tag of its own: search for its words instead.
        if ($words !== "" && module::is_active("search")) {
          url::redirect("search?q=" . urlencode($words), 301);
        }
        throw new Kohana_404_Exception();
      }

      if ($tag->loaded()) {
        item::set_display_context_callback("Tag_Controller::get_display_context", $tag->id);
        // We want to show the item as part of the tag virtual album. Most of this code is below; we'll
        // change $path and $view to let it fall through
        $view = "";
        $path = "";
      }
    }

    if (($path && $path != 'index.php' && $path != 'main.php') || $id) {
      if ($id) {
        // Requests by id are either core.DownloadItem or core.ShowItem requests. Later versions of
        // Gallery 2 don't specify g2_view if it's the default (core.ShowItem). And in some cases
        // (bbcode, embedding) people are using the id style URLs although URL rewriting is enabled.
        $where = [["g2_id", "=", $id]];
        if ($view == "core.DownloadItem") {
          $where[] = ["resource_type", "IN", ["file", "resize", "thumbnail", "full"]];
        } else if ($view) {
          $where[] = ["g2_url", "LIKE", "%" . Database::escape_for_like("g2_view=$view") . "%"];
        } // else: Assuming that the first search hit is sufficiently good.
      } else if ($path) {
        // Gallery 2 urlencode()d its paths except for the slashes, so a "#", "&", "(" or an
        // accented letter in an album or photo name is stored encoded in g2_url.
        $g2_path = str_replace("%2F", "/", urlencode($path));
        $where = [["g2_url", "IN", array_values(array_unique(
          [$path, str_replace(" ", "+", $path), $g2_path]))]];
      } else {
        throw new Kohana_404_Exception();
      }

      $g2_map = ORM::factory("g2_map")
        ->merge_where($where)
        ->find();

      if (!$g2_map->loaded()) {
        throw new Kohana_404_Exception();
      }

      $item = ORM::factory("item", $g2_map->g3_id);
      if (!$item->loaded()) {
        throw new Kohana_404_Exception();
      }
      $resource_type = $g2_map->resource_type;
    } else {
      $item = item::root();
      $resource_type = "album";
    }
    access::required("view", $item);


    // Redirect the user to the new url
    switch ($resource_type) {
    case "thumbnail":
      url::redirect($item->thumb_url(true), 301);

    case "resize":
      url::redirect($item->resize_url(true), 301);

    case "file":
    case "full":
      url::redirect($item->file_url(true), 301);

    case "item":
    case "album":
      url::redirect($item->abs_url(), 301);

    case "group":
    case "user":
    default:
      throw new Kohana_404_Exception();
    }
  }
}
