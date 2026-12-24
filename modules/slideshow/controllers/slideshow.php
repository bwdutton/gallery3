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
class Slideshow_Controller extends Controller {
  /**
   * The full-window slideshow of an album's photos and movies, starting at $start_id (an item in
   * the album) or at the first one.
   */
  public function album($id, $start_id=null) {
    $album = ORM::factory("item", $id);
    access::required("view", $album);
    if (!$album->is_album()) {
      throw new Kohana_404_Exception();
    }

    $items = slideshow::items($album);
    if (!$items) {
      url::redirect($album->abs_url());
    }
    $start = 0;
    foreach ($items as $i => $entry) {
      if ($entry["id"] == $start_id) {
        $start = $i;
      }
    }

    $view = new View("slideshow.html");
    $view->album = $album;
    $view->items = $items;
    $view->start = $start;
    print $view;
  }
}
