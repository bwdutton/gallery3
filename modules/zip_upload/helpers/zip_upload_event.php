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

/**
 * Teaches the Add photos window (Dropzone) to take zip files.
 */
class zip_upload_event_Core {
  public static function add_photos_form($album, $form) {
    $version = module::get_version("zip_upload");
    $config = [
      "chunk" => url::site("zip_upload/chunk/{$album->id}"),
      "start" => url::site("zip_upload/start/{$album->id}"),
      "step" => url::site("zip_upload/step/__ID__"),
      "cancel" => url::site("zip_upload/cancel/__ID__"),
      "css" => url::file("modules/zip_upload/css/zip_upload.css") . "?v=$version",
      "csrf" => access::csrf_token(),
      "chunkSize" => zip_upload::chunk_size(),
      "maxBytes" => zip_upload::max_zip_bytes(),
      "text" => [
        "hint" => (string) t("Drop photos, videos or a zip file here, or click to choose them"),
        "tooBig" => (string) t("This zip is too large. The largest zip the album takes is %max.",
                               ["max" => zip_upload::bytes(zip_upload::max_zip_bytes())]),
        "empty" => (string) t("This zip file is empty."),
        "sending" => (string) t("Sending the zip…"),
        "reading" => (string) t("Reading the zip…"),
        "waiting" => (string) t("Waiting for the zip before it…"),
        "adding" => (string) t("Adding %done of %total"),
        "addedOne" => (string) t("Added 1 photo"),
        "addedMany" => (string) t("Added %count photos"),
        "albumsOne" => (string) t("and made 1 album"),
        "albumsMany" => (string) t("and made %count albums"),
        "skipped" => (string) t("Not added, because they are not photos or videos the album takes (%count):"),
        "problems" => (string) t("Could not be added (%count):"),
        "more" => (string) t("…and %count more"),
        "busy" => (string) t("A zip is still being added. Keep this window open until it has finished."),
        "stopped" => (string) t("Stopped. Photos added so far stay in the album."),
        "failed" => (string) t("The zip could not be added."),
        "lost" => (string) t("The server did not answer. Photos added so far stay in the album; add the zip again to try the rest.")]];

    $form->add_photos->script("")
      ->url("modules/zip_upload/js/zip_upload.js?v=$version")
      ->text("zipUpload.init(" . json_encode($config) . ");");
  }
}
