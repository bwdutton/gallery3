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
 * The Add photos window sends a zip in pieces (chunk), then asks the server to read it (start),
 * then asks for a few photos at a time to be added (step), so that no request runs long and the
 * window can show progress.
 */
class Zip_Upload_Controller extends Controller {
  const STEP_SECONDS = 2.5;

  /** Receive one piece of a zip. */
  public function chunk($album_id) {
    $album = ORM::factory("item", $album_id);
    access::required("view", $album);
    access::required("add", $album);
    if (!$album->is_album()) {
      access::forbidden();
    }
    access::verify_csrf();

    $input = Input::instance();
    $id = $input->post("dzuuid");
    $numbers = [];
    foreach (["dzchunkindex", "dztotalchunkcount", "dztotalfilesize", "dzchunkbyteoffset"]
             as $key) {
      $value = (string) $input->post($key);
      if (!ctype_digit($value) || strlen($value) > 10) {
        return $this->_error(t("Invalid upload"));
      }
      $numbers[$key] = (float) $value;
    }
    $index = $numbers["dzchunkindex"];
    $count = $numbers["dztotalchunkcount"];
    $total = $numbers["dztotalfilesize"];
    $offset = $numbers["dzchunkbyteoffset"];

    if (!zip_upload::valid_id($id) || empty($_FILES["Filedata"]["tmp_name"]) ||
        !is_uploaded_file($_FILES["Filedata"]["tmp_name"]) ||
        !preg_match('/\.zip$/i', $_FILES["Filedata"]["name"])) {
      return $this->_error(t("Invalid upload"));
    }
    if ($total > zip_upload::max_zip_bytes()) {
      return $this->_error(t("This zip is %size; the largest zip the album takes is %max.",
                             ["size" => zip_upload::bytes($total),
                              "max" => zip_upload::bytes(zip_upload::max_zip_bytes())]));
    }
    $total = (int) $total;
    $offset = (int) $offset;
    $length = filesize($_FILES["Filedata"]["tmp_name"]);
    if ($index >= $count || $count > 10000 || $length < 1 || $offset + $length > $total ||
        $length > zip_upload::chunk_size() + 1024) {
      return $this->_error(t("Invalid upload"));
    }

    $lock = zip_upload::lock($id);
    if (!$lock) {
      return $this->_error(t("This zip is already being sent."), 409);
    }
    if (zip_upload::cancel_requested($id)) {
      zip_upload::remove($id);
      zip_upload::unlock($lock);
      return $this->_error(t("Stopped."), 410);
    }
    try {
      $job = zip_upload::load($id);
      if (!$job && $index == 0) {
        zip_upload::cleanup_old();
        $free = zip_upload::free_bytes();
        if ($free !== null && $free < $total * 2.5 + zip_upload::RESERVE_BYTES) {
          zip_upload::remove($id);
          zip_upload::unlock($lock);
          return $this->_error(
            t("There isn't enough free space on the server for this zip (%free free).",
              ["free" => zip_upload::bytes($free)]), 507);
        }
        $job = ["stage" => "upload", "user" => identity::active_user()->id,
                "album" => $album->id, "name" => basename($_FILES["Filedata"]["name"]),
                "size" => $total, "chunks" => (int) $count, "got" => [],
                "created" => time()];
      }
      if (!$job || $job["stage"] != "upload" || $job["user"] != identity::active_user()->id ||
          $job["album"] != $album->id || $job["size"] != $total || $job["chunks"] != $count) {
        zip_upload::unlock($lock);
        return $this->_error(t("This upload has expired. Please add the zip again."));
      }

      if ($index == 0) {
        $magic = file_get_contents($_FILES["Filedata"]["tmp_name"], false, null, 0, 4);
        if ($magic !== "PK\x03\x04" && $magic !== "PK\x05\x06") {
          zip_upload::remove($id);
          zip_upload::unlock($lock);
          return $this->_error(t("This is not a zip file."));
        }
      }

      $out = fopen(zip_upload::path($id, "part"), "c");
      $in = fopen($_FILES["Filedata"]["tmp_name"], "rb");
      if (!$out || !$in || fseek($out, $offset) != 0 ||
          stream_copy_to_stream($in, $out) !== $length) {
        throw new Exception(t("The server could not store the zip. Its disk may be full."));
      }
      fclose($in);
      fclose($out);
      $job["got"][(int) $index] = 1;
      zip_upload::save($id, $job);
      if (zip_upload::cancel_requested($id)) {
        // Cancelled while this piece arrived.
        zip_upload::remove($id);
        zip_upload::unlock($lock);
        return $this->_error(t("Stopped."), 410);
      }
    } catch (Exception $e) {
      zip_upload::remove($id);
      zip_upload::unlock($lock);
      Kohana_Log::add("error", "zip_upload chunk: " . $e->getMessage());
      return $this->_error($e->getMessage(), 500);
    }
    zip_upload::unlock($lock);
    json::reply(["result" => "ok"]);
  }

  /** All pieces are here: read the zip's contents and prepare to add them. */
  public function start($album_id) {
    $album = ORM::factory("item", $album_id);
    access::required("view", $album);
    access::required("add", $album);
    if (!$album->is_album()) {
      access::forbidden();
    }
    $id = Input::instance()->post("uuid");
    $job = zip_upload::load($id);
    if (!$job || $job["stage"] != "upload" || $job["user"] != identity::active_user()->id ||
        $job["album"] != $album->id) {
      access::verify_csrf();
      return $this->_error(t("This upload has expired. Please add the zip again."));
    }

    $form = zip_upload::add_form($album);
    $form->validate();   // reads the window's fields (such as tags) and checks the csrf token

    $lock = zip_upload::lock($id);
    if (!$lock) {
      return $this->_error(t("This zip is already being read."), 409);
    }
    if (zip_upload::cancel_requested($id)) {
      zip_upload::remove($id);
      zip_upload::unlock($lock);
      return $this->_error(t("Stopped."), 410);
    }
    $zip = zip_upload::path($id, "zip");
    try {
      clearstatcache();
      if (count($job["got"]) != $job["chunks"] ||
          filesize(zip_upload::path($id, "part")) != $job["size"]) {
        throw new Zip_Upload_Exception(t("Part of the zip did not arrive. Please add it again."));
      }
      rename(zip_upload::path($id, "part"), $zip);
      $contents = zip_upload::read_directory($zip, $album);
      if (!$contents["files"]) {
        throw new Zip_Upload_Exception(t("There are no photos or videos in this zip."));
      }
      $free = zip_upload::free_bytes();
      if ($free !== null && $free < $contents["bytes"] * 1.3 + zip_upload::RESERVE_BYTES) {
        throw new Zip_Upload_Exception(
          t("There isn't enough free space on the server for the photos in this zip (%free free).",
            ["free" => zip_upload::bytes($free)]));
      }
    } catch (Exception $e) {
      zip_upload::remove($id);
      zip_upload::unlock($lock);
      if (!($e instanceof Zip_Upload_Exception)) {
        Kohana_Log::add("error", "zip_upload start: " . $e->getMessage());
      }
      return $this->_error($e->getMessage());
    }

    // Like the normal uploader: one batch, so notifications go out once, when Done is clicked.
    if (!batch::in_progress()) {
      batch::start();
    }

    $job = ["stage" => "add", "user" => $job["user"], "album" => $album->id,
            "name" => $job["name"], "files" => $contents["files"],
            "skipped" => $contents["skipped"], "problems" => $contents["problems"],
            "fields" => zip_upload::form_values($form), "pos" => 0, "current" => null,
            "added" => 0, "albums" => [], "new_albums" => 0, "lock_waits" => 0,
            "created" => time()];
    zip_upload::save($id, $job);
    if (zip_upload::cancel_requested($id)) {
      // Cancelled while the zip was being read.
      zip_upload::remove($id);
      zip_upload::unlock($lock);
      return $this->_error(t("Stopped."), 410);
    }
    zip_upload::unlock($lock);
    json::reply(["result" => "ok", "total" => count($job["files"])]);
  }

  /** Add photos from the zip for a couple of seconds, then report progress. */
  public function step($id) {
    access::verify_csrf();
    $job = zip_upload::load($id);
    if (!$job || $job["stage"] != "add") {
      return $this->_error(t("This upload has expired. Please add the zip again."), 410);
    }
    if ($job["user"] != identity::active_user()->id) {
      access::forbidden();
    }
    $album = ORM::factory("item", $job["album"]);
    access::required("view", $album);
    access::required("add", $album);
    if (!$album->is_album()) {
      access::forbidden();
    }

    $lock = zip_upload::lock($id);
    if (!$lock) {
      json::reply(["result" => "busy"]);
      return;
    }

    $form = zip_upload::add_form($album);
    foreach ($job["fields"] as $name => $value) {
      if (isset($form->add_photos->inputs[$name])) {
        $input = $form->add_photos->inputs[$name];
        // A dropdown keeps its choice in "selected"; value() would be ignored.
        if ($input instanceof Form_Dropdown) {
          $input->selected($value);
        } else {
          $input->value($value);
        }
      }
    }

    $zip = zip_upload::path($id, "zip");
    $total = count($job["files"]);
    $start = microtime(true);
    try {
      if ($job["current"] !== null) {
        // The last request stopped while adding this file: don't try it again.
        $job["problems"][] =
          (string) t("%name: the server stopped while adding it", ["name" => $job["current"]]);
        $job["current"] = null;
      }
      while ($job["pos"] < $total) {
        clearstatcache();
        if (zip_upload::cancel_requested($id) || !is_file($zip)) {
          // Cancelled while this step was running.
          zip_upload::remove($id);
          zip_upload::unlock($lock);
          return $this->_error(t("Stopped. Photos added so far stay in the album."), 410);
        }
        $file = $job["files"][$job["pos"]];
        $job["pos"]++;
        $job["current"] = $file["p"];
        zip_upload::save($id, $job);
        try {
          $this->_add($job, $album, $zip, $file, $form);
          $job["added"]++;
        } catch (Exception $e) {
          $locked = str_contains($e->getMessage(), "UNABLE_TO_LOCK");
          if ($locked && $job["lock_waits"] < 10) {
            // Gallery was busy saving another upload: try this file again shortly.
            $job["pos"]--;
            $job["lock_waits"]++;
            $job["current"] = null;
            zip_upload::save($id, $job);
            zip_upload::unlock($lock);
            json::reply(["result" => "busy"]);
            return;
          }
          $job["problems"][] = (string) t("%name: %reason", [
            "name" => $file["p"], "reason" => $this->_reason($e)]);
          Kohana_Log::add("error", "zip_upload {$file['p']}: " . $e->getMessage());
        }
        $job["lock_waits"] = 0;
        $job["current"] = null;
        zip_upload::save($id, $job);
        if (microtime(true) - $start >= self::STEP_SECONDS) {
          break;
        }
      }
    } catch (Exception $e) {
      zip_upload::unlock($lock);
      Kohana_Log::add("error", "zip_upload step: " . $e->getMessage());
      return $this->_error($e->getMessage(), 500);
    }
    if (zip_upload::cancel_requested($id)) {
      // Cancelled while this step added its last photo.
      zip_upload::remove($id);
      zip_upload::unlock($lock);
      return $this->_error(t("Stopped. Photos added so far stay in the album."), 410);
    }
    zip_upload::unlock($lock);

    if ($job["pos"] < $total) {
      json::reply(["result" => "ok", "done" => false, "pos" => $job["pos"],
                   "added" => $job["added"], "total" => $total]);
      return;
    }

    zip_upload::remove($id);
    if ($job["added"]) {
      log::success("content",
                   t2("Added one photo or video from %name", "Added %count photos and videos from %name",
                      $job["added"], ["name" => $job["name"]]),
                   html::anchor($album->url(), t("view album")));
      message::success(
        t2("Added one photo from %name", "Added %count photos from %name",
           $job["added"], ["name" => $job["name"]]));
    }
    json::reply(["result" => "ok", "done" => true, "pos" => $job["pos"],
                 "added" => $job["added"], "total" => $total,
                 "albums" => $job["new_albums"],
                 "skipped" => array_slice($job["skipped"], 0, 200),
                 "skipped_count" => count($job["skipped"]),
                 "problems" => array_slice($job["problems"], 0, 200),
                 "problem_count" => count($job["problems"])]);
  }

  /** Stop an upload: remove the zip from the server.  Photos already added stay. */
  public function cancel($id) {
    access::verify_csrf();
    $job = zip_upload::load($id);
    if ($job) {
      // Only the user who started an upload may stop it.
      if ($job["user"] != identity::active_user()->id) {
        access::forbidden();
      }
      $lock = zip_upload::lock($id);
      if ($lock) {
        zip_upload::remove($id);
        zip_upload::unlock($lock);
      } else {
        // A request is working on this upload: it finishes its photo or piece, then stops and
        // removes the upload's files itself.
        zip_upload::request_cancel($id);
      }
    }
    json::reply(["result" => "ok"]);
  }

  private function _error($message, $status=400) {
    $texts = [400 => "Bad Request", 409 => "Conflict", 410 => "Gone",
              500 => "Internal Server Error", 507 => "Insufficient Storage"];
    header("HTTP/1.1 $status " . $texts[$status]);
    json::reply(["error" => (string) $message]);
  }

  private function _reason($e) {
    if ($e instanceof ORM_Validation_Exception) {
      $errors = $e->validation->errors();
      if (isset($errors["name"]) && $errors["name"] == "illegal_data_file_extension") {
        return t("the name has more than one dot, or the wrong ending");
      }
      if (isset($errors["mime_type"])) {
        return t("not a photo or video the album can read");
      }
      return t("Gallery refused it (%errors)", ["errors" => implode(", ", array_keys($errors))]);
    }
    return $e->getMessage();
  }

  /** Add one file from the zip, making albums for its folders first. */
  private function _add(&$job, $album, $zip, $file, $form) {
    $parent = $this->_folder($job, $album, dirname($file["p"]));
    $name = basename($file["p"]);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $tmp = system::temp_filename("zip_", $ext);
    zip_upload::extract($zip, $file, $tmp);

    $item = ORM::factory("item");
    $item->type = legal_file::get_photo_extensions($ext) ? "photo" : "movie";
    $item->name = $name;
    $item->title = item::convert_filename_to_title($name);
    $item->parent_id = $parent->id;
    $item->owner_id = identity::active_user()->id;
    $item->set_data_file($tmp);
    $item->save();
    module::event("add_photos_form_completed", $item, $form);
  }

  /** The album for a folder in the zip: one made earlier, an existing one, or a new one. */
  private function _folder(&$job, $album, $dir) {
    if ($dir === "" || $dir === ".") {
      return $album;
    }
    if (isset($job["albums"][$dir])) {
      $found = ORM::factory("item", $job["albums"][$dir]);
      if ($found->loaded()) {
        return $found;
      }
    }
    $parent = $this->_folder($job, $album, dirname($dir));
    $name = basename($dir);
    $existing = ORM::factory("item")
      ->where("parent_id", "=", $parent->id)
      ->where("type", "=", "album")
      ->where("name", "=", legal_file::sanitize_dirname($name))
      ->find();
    if ($existing->loaded() && access::can("add", $existing)) {
      $folder = $existing;
    } else {
      $folder = ORM::factory("item");
      $folder->type = "album";
      $folder->parent_id = $parent->id;
      $folder->name = $name;
      $folder->title = trim(preg_replace("/ +/", " ", strtr($name, "_", " ")));
      $folder->owner_id = identity::active_user()->id;
      $folder->sort_order = $parent->sort_order;
      $folder->sort_column = $parent->sort_column;
      // A top-level album can't take the slug of one of Gallery's pages ("movies", "tags"...):
      // the item model refuses it as reserved, and every photo in the folder would fail.
      if ($parent->id == item::root()->id) {
        $slug = item::convert_filename_to_slug($name);
        if (Kohana::auto_load("{$slug}_Controller")) {
          $folder->slug = "$slug-album";
        }
      }
      $folder->save();
      $job["new_albums"]++;
    }
    $job["albums"][$dir] = $folder->id;
    return $folder;
  }
}
