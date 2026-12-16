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
class Permissions_Controller_Test extends Gallery_Unit_Test_Case {
  public function form_renders_a_column_for_every_group_test() {
    identity::set_active_user(identity::admin_user());
    $album = test::random_album();

    $controller = new Permissions_Controller();
    ob_start();
    $controller->form($album->id);
    $results = ob_get_clean();

    foreach (identity::groups() as $group) {
      $this->assert_true(
        strpos($results, "set('allow',{$group->id},") !== false ||
        strpos($results, "set('deny',{$group->id},") !== false,
        "missing permission links for group {$group->id}");
    }
  }
}
