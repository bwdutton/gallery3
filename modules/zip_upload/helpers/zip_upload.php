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
 * Reads a zip file one photo at a time, in plain PHP: it needs neither the zip extension nor an
 * unzip program, and never unpacks the whole zip to disk.
 */
class zip_upload_Core {
  const MAX_ENTRY_BYTES = 1073741824;   // 1 GiB for one photo or video
  const RESERVE_BYTES = 1073741824;     // always leave 1 GiB free on the server
  const READ_BYTES = 32768;

  /**
   * The largest zip an admin allows (Admin > Settings > Advanced: zip_upload max_zip_size_mb).
   * On 32-bit PHP, file offsets must stay under 2 GiB.
   */
  public static function max_zip_bytes() {
    $bytes = (float) module::get_var("zip_upload", "max_zip_size_mb", 1024) * 1048576;
    if (PHP_INT_SIZE == 4) {
      $bytes = min($bytes, 2147483647 - 1048576);
    }
    return max(1048576, $bytes);
  }

  /** The most photos and videos one zip may hold (zip_upload max_files). */
  public static function max_files() {
    return max(1, (int) module::get_var("zip_upload", "max_files", 1000));
  }

  /** Folder for uploads in progress: inside var/tmp, which Apache refuses to serve. */
  public static function dir() {
    $dir = TMPPATH . "zip_upload/";
    if (!is_dir($dir)) {
      @mkdir($dir, 0775, true);
    }
    return $dir;
  }

  public static function valid_id($id) {
    return is_string($id) &&
      preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id);
  }

  /** Size of each piece the browser sends: below PHP's upload limits, at most 8 MiB. */
  public static function chunk_size() {
    $limit = min(num::convert_to_bytes(ini_get("upload_max_filesize")),
                 num::convert_to_bytes(ini_get("post_max_size")));
    return (int) max(262144, min(8388608, $limit - 131072));
  }

  public static function free_bytes() {
    $free = @disk_free_space(VARPATH);
    return $free === false ? null : (float) $free;
  }

  public static function bytes($bytes) {
    $bytes = (float) $bytes;
    if ($bytes >= 1073741824) {
      return sprintf("%.1f GB", $bytes / 1073741824);
    }
    return sprintf("%d MB", max(1, round($bytes / 1048576)));
  }

  /** Remove uploads that were abandoned more than a day ago. */
  public static function cleanup_old() {
    foreach ((array) glob(self::dir() . "*") as $file) {
      if (is_file($file) && $file != self::dir() . ".htaccess" && filemtime($file) < time() - 86400) {
        @unlink($file);
      }
    }
  }

  public static function path($id, $ext) {
    return self::dir() . "$id.$ext";
  }

  public static function load($id) {
    if (!self::valid_id($id) || !is_file(self::path($id, "json"))) {
      return null;
    }
    $job = json_decode(file_get_contents(self::path($id, "json")), true);
    return is_array($job) ? $job : null;
  }

  public static function save($id, $job) {
    $file = self::path($id, "json");
    if (file_put_contents("$file.tmp", json_encode($job)) === false || !rename("$file.tmp", $file)) {
      throw new Exception(t("The server could not save the upload's progress."));
    }
  }

  /**
   * Remove an upload's files.  Call it holding the upload's lock.  The lock file itself stays:
   * deleting it while another request has it open would let a third request lock a new file
   * alongside.  cleanup_old() removes lock files a day after their last use.
   */
  public static function remove($id) {
    foreach (["part", "zip", "json", "json.tmp", "cancel"] as $ext) {
      @unlink(self::path($id, $ext));
    }
  }

  /** One request at a time per upload. Returns the lock handle, or null if it is busy. */
  public static function lock($id) {
    $handle = fopen(self::path($id, "lock"), "c");
    if (!$handle || !flock($handle, LOCK_EX | LOCK_NB)) {
      if ($handle) {
        fclose($handle);
      }
      return null;
    }
    touch(self::path($id, "lock"));   // in use: cleanup_old() leaves it alone
    return $handle;
  }

  /**
   * Ask the request that holds an upload's lock to stop it (cancel() could not lock it).  That
   * request removes the upload's files when it sees this.
   */
  public static function request_cancel($id) {
    @file_put_contents(self::path($id, "cancel"), "");
  }

  public static function cancel_requested($id) {
    clearstatcache(true, self::path($id, "cancel"));
    return is_file(self::path($id, "cancel"));
  }

  public static function unlock($handle) {
    if ($handle) {
      flock($handle, LOCK_UN);
      fclose($handle);
    }
  }

  /**
   * The form the Add photos window posts, so that other modules' fields (such as tags) apply
   * to photos from a zip as well.
   */
  public static function add_form($album) {
    $form = new Forge("uploader/finish", "", "post", ["id" => "gAddPhotosForm"]);
    $form->group("add_photos");
    module::event("add_photos_form", $album, $form);
    return $form;
  }

  public static function form_values($form) {
    $values = [];
    foreach ($form->add_photos->inputs as $name => $input) {
      if ($name && !($input instanceof Form_Script)) {
        $values[$name] = $input->value;
      }
    }
    return $values;
  }

  // ---------------------------------------------------------------- reading the zip

  private static function u32($bin, $at) {
    $value = unpack("V", substr($bin, $at, 4));
    $value = $value[1];
    return $value < 0 ? $value + 4294967296 : $value;   // 32-bit PHP: unsigned as float
  }

  private static function u16($bin, $at) {
    $value = unpack("v", substr($bin, $at, 2));
    return $value[1];
  }

  private static function u64($bin, $at) {
    if (self::u32($bin, $at + 4) != 0) {
      throw new Zip_Upload_Exception(t("This zip is too large."));
    }
    return self::u32($bin, $at);
  }

  private static function damaged() {
    return new Zip_Upload_Exception(t("This zip file is damaged or incomplete."));
  }

  private static function cp437($name) {
    if (function_exists("iconv")) {
      $converted = @iconv("CP437", "UTF-8//TRANSLIT", $name);
      if ($converted !== false) {
        return $converted;
      }
    }
    return preg_replace('/[\x80-\xff]/', "_", $name);
  }

  /** True if a folder's name is the album's name, title or slug (case and accents aside). */
  public static function same_name($folder, $album) {
    if (!$album || !$album->loaded()) {
      return false;
    }
    $folder = trim($folder);
    foreach ([(string) $album->name, (string) $album->title] as $name) {
      if ($name !== "" && mb_strtolower(trim($name)) === mb_strtolower($folder)) {
        return true;
      }
    }
    $slug = item::convert_filename_to_slug($folder);
    return $slug !== "" && strcasecmp($slug, (string) $album->slug) == 0;
  }

  /**
   * Read the zip's table of contents.  Returns the photos and videos to add (in a natural order),
   * the files that are not photos or videos, and problems with single files.  If everything is in
   * one folder named like $album (the album the zip is added to), that folder is taken off.
   */
  public static function read_directory($zip, $album=null) {
    $size = filesize($zip);
    $handle = fopen($zip, "rb");
    if (!$handle || $size < 22) {
      throw new Zip_Upload_Exception(t("This is not a zip file."));
    }
    $tail_length = min($size, 65557);
    fseek($handle, $size - $tail_length);
    $tail = fread($handle, $tail_length);
    $at = strrpos($tail, "PK\x05\x06");
    if ($at === false || strlen($tail) - $at < 22) {
      fclose($handle);
      throw new Zip_Upload_Exception(t("This is not a zip file, or it is incomplete."));
    }
    $end = $size - $tail_length + $at;
    if (self::u16($tail, $at + 4) != 0 || self::u16($tail, $at + 6) != 0) {
      fclose($handle);
      throw new Zip_Upload_Exception(t("This zip is split into parts. Please make one zip file."));
    }
    $count = self::u16($tail, $at + 10);
    $cd_size = self::u32($tail, $at + 12);
    $cd_offset = self::u32($tail, $at + 16);

    if ($count == 0xFFFF || $cd_size == 0xFFFFFFFF || $cd_offset == 0xFFFFFFFF) {
      // Zip64: the real numbers are in another record just before this one.
      fseek($handle, max(0, $end - 20));
      $locator = fread($handle, 20);
      if (strlen($locator) != 20 || !str_starts_with($locator, "PK\x06\x07")) {
        fclose($handle);
        throw self::damaged();
      }
      $at64 = self::u64($locator, 8);
      fseek($handle, $at64);
      $record = fread($handle, 56);
      if (strlen($record) != 56 || !str_starts_with($record, "PK\x06\x06")) {
        fclose($handle);
        throw self::damaged();
      }
      $count = self::u64($record, 32);
      $cd_size = self::u64($record, 40);
      $cd_offset = self::u64($record, 48);
      $end = $at64;
    }

    if ($cd_offset + $cd_size > $end || $cd_size > 33554432 || $count > 65535) {
      fclose($handle);
      throw self::damaged();
    }
    fseek($handle, $cd_offset);
    $cd = $cd_size ? fread($handle, $cd_size) : "";
    fclose($handle);
    if (strlen($cd) != $cd_size) {
      throw self::damaged();
    }

    $files = [];
    $skipped = [];
    $problems = [];
    $bytes = 0;
    $p = 0;
    for ($i = 0; $i < $count; $i++) {
      if ($p + 46 > $cd_size || substr($cd, $p, 4) != "PK\x01\x02") {
        throw self::damaged();
      }
      $made_by = self::u16($cd, $p + 4);
      $flags = self::u16($cd, $p + 8);
      $method = self::u16($cd, $p + 10);
      $crc = bin2hex(strrev(substr($cd, $p + 16, 4)));
      $csize = self::u32($cd, $p + 20);
      $usize = self::u32($cd, $p + 24);
      $name_length = self::u16($cd, $p + 28);
      $extra_length = self::u16($cd, $p + 30);
      $comment_length = self::u16($cd, $p + 32);
      $unix_mode = self::u16($cd, $p + 40);     // high half of the external attributes
      $offset = self::u32($cd, $p + 42);
      $name = substr($cd, $p + 46, $name_length);
      $extra = substr($cd, $p + 46 + $name_length, $extra_length);
      $p += 46 + $name_length + $extra_length + $comment_length;

      // Extra fields: zip64 sizes, and the Unicode name some Windows tools add.
      $unicode_name = null;
      for ($e = 0; $e + 4 <= strlen($extra);) {
        $id = self::u16($extra, $e);
        $length = self::u16($extra, $e + 2);
        $data = substr($extra, $e + 4, $length);
        $e += 4 + $length;
        if ($id == 0x0001) {
          $at = 0;
          if ($usize == 0xFFFFFFFF) { $usize = self::u64($data, $at); $at += 8; }
          if ($csize == 0xFFFFFFFF) { $csize = self::u64($data, $at); $at += 8; }
          if ($offset == 0xFFFFFFFF) { $offset = self::u64($data, $at); $at += 8; }
        } else if ($id == 0x7075 && $length > 5 && ord($data[0]) == 1) {
          $unicode_name = substr($data, 5);
        }
      }

      if (!($flags & 0x0800)) {
        if ($unicode_name !== null && mb_check_encoding($unicode_name, "UTF-8")) {
          $name = $unicode_name;
        } else if (!mb_check_encoding($name, "UTF-8")) {
          $name = self::cp437($name);       // Windows' own zip uses the DOS character set
        }
      }
      if (class_exists("Normalizer")) {
        $name = Normalizer::normalize($name, Normalizer::FORM_C);  // Mac names: é as one letter
      }
      $name = str_replace("\\", "/", $name);
      if (str_ends_with($name, "/")) {
        continue;                           // folders follow from the files in them
      }

      $parts = [];
      $unsafe = false;
      foreach (explode("/", $name) as $part) {
        $part = trim($part);
        if ($part === "" || $part === ".") {
          continue;
        }
        if ($part === "..") {
          $unsafe = true;
          break;
        }
        $parts[] = $part;
      }
      if ($unsafe) {
        $problems[] = (string) t("%name: its path leads outside the zip", ["name" => $name]);
        continue;
      }
      if (!$parts) {
        continue;
      }
      $shown = implode("/", $parts);

      // Hidden files and the clutter Macs and Windows leave in zips.
      $base = end($parts);
      $hidden = in_array(strtolower($base), ["thumbs.db", "desktop.ini"]);
      foreach ($parts as $part) {
        if ($part[0] == "." || $part == "__MACOSX") {
          $hidden = true;
        }
      }
      if ($hidden) {
        continue;
      }
      if (($made_by >> 8) == 3 && ($unix_mode & 0xF000) == 0xA000) {
        $problems[] = (string) t("%name: a link, not a file", ["name" => $shown]);
        continue;
      }

      $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
      if (!$ext || !legal_file::get_extensions($ext) ||
          (legal_file::get_movie_extensions($ext) && !legal_file::get_photo_extensions($ext) &&
           !movie::allow_uploads())) {
        $skipped[] = $shown;
        continue;
      }
      if ($flags & 0x0001) {
        $problems[] = (string) t("%name: protected with a password", ["name" => $shown]);
        continue;
      }
      if ($method != 0 && $method != 8) {
        $problems[] = (string) t("%name: packed in a way this uploader can't read", ["name" => $shown]);
        continue;
      }
      if ($usize == 0) {
        $problems[] = (string) t("%name: the file is empty", ["name" => $shown]);
        continue;
      }
      if ($usize > self::MAX_ENTRY_BYTES) {
        $problems[] = (string) t("%name: larger than 1 GB", ["name" => $shown]);
        continue;
      }
      if ($offset + $csize > $size) {
        throw self::damaged();
      }

      $files[] = ["p" => $parts, "o" => (int) $offset, "c" => (int) $csize,
                  "u" => (int) $usize, "m" => $method, "crc" => $crc];
      $bytes += $usize;
    }

    if (count($files) > self::max_files()) {
      throw new Zip_Upload_Exception(
        t("This zip has %count photos and videos; one zip can hold at most %max.",
          ["count" => count($files), "max" => self::max_files()]));
    }

    // Folders become albums.  But a zip of one folder named like the album it is added to
    // ("Christmas.zip" holding "Christmas/IMG_1.jpg, ..." added to the album Christmas) adds the
    // folder's contents, instead of an album Christmas inside the album Christmas.
    $top = null;
    $wrapped = count($files) > 0;
    foreach ($files as $file) {
      if (count($file["p"]) < 2 || ($top !== null && $file["p"][0] !== $top)) {
        $wrapped = false;
        break;
      }
      $top = $file["p"][0];
    }
    if ($wrapped && !self::same_name($top, $album)) {
      $wrapped = false;
    }
    foreach ($files as &$file) {
      if ($wrapped) {
        array_shift($file["p"]);
      }
      $file["p"] = implode("/", $file["p"]);
    }
    unset($file);

    usort($files, function($a, $b) {
      $da = dirname($a["p"]);
      $db = dirname($b["p"]);
      return $da == $db ? strnatcasecmp(basename($a["p"]), basename($b["p"])) : strnatcasecmp($da, $db);
    });

    return ["files" => $files, "skipped" => $skipped, "problems" => $problems,
            "bytes" => $bytes];
  }

  /** Copy one photo or video out of the zip into $target, checking its size and checksum. */
  public static function extract($zip, $file, $target) {
    $in = fopen($zip, "rb");
    if (!$in) {
      throw self::damaged();
    }
    fseek($in, $file["o"]);
    $header = fread($in, 30);
    if (strlen($header) != 30 || !str_starts_with($header, "PK\x03\x04")) {
      fclose($in);
      throw self::damaged();
    }
    fseek($in, $file["o"] + 30 + self::u16($header, 26) + self::u16($header, 28));

    $out = fopen($target, "wb");
    if (!$out) {
      fclose($in);
      throw new Exception(t("The server could not write a temporary file."));
    }
    $inflate = $file["m"] == 8 ? inflate_init(ZLIB_ENCODING_RAW) : null;
    $crc = hash_init("crc32b");
    $left = $file["c"];
    $written = 0;
    try {
      while ($left > 0) {
        $data = fread($in, (int) min(self::READ_BYTES, $left));
        if ($data === false || $data === "") {
          throw self::damaged();
        }
        $left -= strlen($data);
        if ($inflate) {
          $data = @inflate_add($inflate, $data, $left > 0 ? ZLIB_SYNC_FLUSH : ZLIB_FINISH);
          if ($data === false) {
            throw self::damaged();
          }
        }
        $written += strlen($data);
        if ($written > $file["u"]) {
          throw self::damaged();
        }
        hash_update($crc, $data);
        if (fwrite($out, $data) !== strlen($data)) {
          throw new Exception(t("The server's disk is full."));
        }
      }
      if ($written != $file["u"] || hash_final($crc) !== $file["crc"]) {
        throw self::damaged();
      }
    } finally {
      fclose($in);
      fclose($out);
    }
  }
}

class Zip_Upload_Exception extends Exception {
  public function __construct($message) {
    parent::__construct((string) $message);
  }
}
