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
class Slideshow_Helper_Test extends Gallery_Unit_Test_Case {
  public function setup() {
    identity::set_active_user(identity::admin_user());
  }

  public function teardown() {
    identity::set_active_user(identity::admin_user());
  }

  public function has_photos_test() {
    $album = test::random_album();
    $this->assert_false(slideshow::has_photos($album), "an empty album");

    test::random_album($album);
    $this->assert_false(slideshow::has_photos($album->reload()), "only a sub-album");

    test::random_photo($album);
    $this->assert_true(slideshow::has_photos($album->reload()), "a photo");

    $photo = test::random_photo();
    $this->assert_false(slideshow::has_photos($photo), "a photo is not an album");
  }

  public function items_test() {
    $album = test::random_album();
    $photo = test::random_photo_unsaved($album);
    $photo->title = "Tom's <b>\"best\"</b>";
    $photo->description = "<script>alert(1)</script>Line 1\nLine 2";
    $photo->save();
    $movie = test::random_movie($album);
    test::random_album($album);

    $items = slideshow::items($album->reload());
    $this->assert_equal(2, count($items), "photos and movies, not albums");

    $by_id = [];
    foreach ($items as $entry) {
      $by_id[$entry["id"]] = $entry;
    }
    $entry = $by_id[$photo->id];
    $this->assert_equal("Tom's <b>\"best\"</b>", $entry["t"], "the title as plain text");
    $this->assert_false(str_contains($entry["d"], "<script"), "the description is purified");
    $this->assert_true(str_contains($entry["d"], "<br />"), "line breaks are kept");
    $this->assert_equal($photo->resize_url(), $entry["r"][0]);
    $this->assert_equal($photo->file_url(), $entry["f"][0]);
    $this->assert_false(isset($entry["m"]));

    $entry = $by_id[$movie->id];
    $this->assert_equal(1, $entry["m"]);
    $this->assert_equal($entry["th"], $entry["r"], "a movie shows its thumbnail");
    $this->assert_equal($movie->file_url(), $entry["v"][0]);
  }

  public function description_that_repeats_the_title_is_left_out_test() {
    $album = test::random_album();
    $photo = test::random_photo_unsaved($album);
    $photo->title = "Sunset";
    $photo->description = " sunset ";
    $photo->save();

    $items = slideshow::items($album->reload());
    $this->assert_equal("", $items[0]["d"]);
  }

  public function no_full_size_without_view_full_test() {
    $album = test::random_album();
    $photo = test::random_photo($album);
    $movie = test::random_movie($album);
    $album = $album->reload();   // adding items changed the album in the db
    access::allow(identity::everybody(), "view", $album);
    access::deny(identity::everybody(), "view_full", $album);

    identity::set_active_user(identity::guest());
    $by_id = [];
    foreach (slideshow::items($album->reload()) as $entry) {
      $by_id[$entry["id"]] = $entry;
    }
    $this->assert_false(isset($by_id[$photo->id]["f"]), "no full-size photo");
    $this->assert_false(isset($by_id[$movie->id]["v"]), "no movie file");
    $this->assert_equal(1, $by_id[$movie->id]["m"], "the movie is still listed");
  }
}
