<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace core\navigation;

use core\tests\navigation\exposed_settings_navigation;

/**
 * Tests for
 *
 * @package    core
 * @category   test
 * @copyright  2025 Andrew Lyons <andrew@nicols.co.uk>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(settings_navigation::class)]
final class settings_navigation_test extends \advanced_testcase {
    public function test_setting___construct(): settings_navigation {
        global $PAGE, $SITE;

        $this->resetAfterTest(false);

        $PAGE->set_url('/');
        $PAGE->set_course($SITE);

        $node = new exposed_settings_navigation();

        return $node;
    }

    /**
     * @param mixed $node
     * @return mixed
     */
    #[\PHPUnit\Framework\Attributes\Depends('test_setting___construct')]
    public function test_setting__initialise($node): settings_navigation {
        $this->resetAfterTest(false);

        $node->initialise();
        $this->assertEquals($node->id, 'settingsnav');

        return $node;
    }


    /**
     * @param mixed $node
     * @return mixed
     */
    #[\PHPUnit\Framework\Attributes\Depends('test_setting__initialise')]
    public function test_setting_in_alternative_role($node): void {
        $this->resetAfterTest();

        $this->assertFalse($node->exposed_in_alternative_role());
    }

    /**
     * Test that users with the correct permissions can view the preferences page.
     */
    public function test_can_view_user_preferences(): void {
        global $PAGE, $DB, $SITE;
        $this->resetAfterTest();

        $persontoview = $this->getDataGenerator()->create_user();
        $persondoingtheviewing = $this->getDataGenerator()->create_user();

        $PAGE->set_url('/');
        $PAGE->set_course($SITE);

        // Check that a standard user can not view the preferences page.
        $studentrole = $DB->get_record('role', ['shortname' => 'student']);
        $this->getDataGenerator()->role_assign($studentrole->id, $persondoingtheviewing->id);
        $this->setUser($persondoingtheviewing);
        $settingsnav = new exposed_settings_navigation();
        $settingsnav->initialise();
        $settingsnav->extend_for_user($persontoview->id);
        $this->assertFalse($settingsnav->can_view_user_preferences($persontoview->id));

        // Set persondoingtheviewing as a manager.
        $managerrole = $DB->get_record('role', ['shortname' => 'manager']);
        $this->getDataGenerator()->role_assign($managerrole->id, $persondoingtheviewing->id);
        $settingsnav = new exposed_settings_navigation();
        $settingsnav->initialise();
        $settingsnav->extend_for_user($persontoview->id);
        $this->assertTrue($settingsnav->can_view_user_preferences($persontoview->id));

        // Check that the admin can view the preferences page.
        $this->setAdminUser();
        $settingsnav = new exposed_settings_navigation();
        $settingsnav->initialise();
        $settingsnav->extend_for_user($persontoview->id);
        $preferencenode = $settingsnav->find('userviewingsettings' . $persontoview->id, null);
        $this->assertTrue($settingsnav->can_view_user_preferences($persontoview->id));
    }

    /**
     * Test that the Passkeys preferences link appears whenever passkeys can be managed.
     */
    public function test_passkeys_link_in_user_preferences(): void {
        global $DB, $PAGE, $SITE;
        $this->resetAfterTest();

        $PAGE->set_url('/');
        $PAGE->set_course($SITE);

        $user = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();

        $findownlink = function () use ($user): ?\navigation_node {
            $settingsnav = new exposed_settings_navigation();
            $settingsnav->initialise();
            $prefs = $settingsnav->find('usercurrentsettings', null);
            $node = $prefs ? $prefs->find('passkeys', \navigation_node::TYPE_SETTING) : false;
            return $node ?: null;
        };

        $findotherlink = function () use ($other): ?\navigation_node {
            $settingsnav = new exposed_settings_navigation();
            $settingsnav->initialise();
            $settingsnav->extend_for_user($other->id);
            $prefs = $settingsnav->find('userviewingsettings' . $other->id, null);
            $node = $prefs ? $prefs->find('passkeys', \navigation_node::TYPE_SETTING) : false;
            return $node ?: null;
        };

        // Own user with passkeys enabled and none registered sees /user/passkeys.php.
        set_config('enablepasskeys', 1);
        $this->setUser($user);
        $node = $findownlink();
        $this->assertNotNull($node);
        $this->assertSame('/user/passkeys.php', $node->action->out_as_local_url(false));

        // Own user with passkeys disabled and none registered does not see the link.
        set_config('enablepasskeys', 0);
        $this->assertNull($findownlink());

        // Own user with an existing passkey still sees the link when passkeys are disabled.
        $DB->insert_record('user_passkeys', (object) [
            'userid' => $user->id,
            'credentialid' => 'cred-user',
            'credentialidhash' => hash('sha256', 'cred-user'),
            'userhandle' => bin2hex(random_bytes(32)),
            'publickey' => 'PEM',
            'algorithm' => -7,
            'signcount' => 0,
            'name' => 'Laptop',
            'aaguid' => '00000000-0000-0000-0000-000000000000',
            'backupeligible' => 0,
            'timecreated' => time(),
            'timelastused' => 0,
        ]);
        $node = $findownlink();
        $this->assertNotNull($node);
        $this->assertSame('/user/passkeys.php', $node->action->out_as_local_url(false));

        // Own user with an existing passkey still sees the link when auth no longer supports passkeys.
        set_config('enablepasskeys', 1);
        $DB->set_field('user', 'auth', 'nologin', ['id' => $user->id]);
        $this->setUser($DB->get_record('user', ['id' => $user->id]));
        $node = $findownlink();
        $this->assertNotNull($node);
        $this->assertSame('/user/passkeys.php', $node->action->out_as_local_url(false));

        // Admin viewing another user sees the link only when that user has a passkey.
        $this->setAdminUser();
        $this->assertNull($findotherlink());

        $DB->insert_record('user_passkeys', (object) [
            'userid' => $other->id,
            'credentialid' => 'cred-other',
            'credentialidhash' => hash('sha256', 'cred-other'),
            'userhandle' => bin2hex(random_bytes(32)),
            'publickey' => 'PEM',
            'algorithm' => -7,
            'signcount' => 0,
            'name' => 'Phone',
            'aaguid' => '00000000-0000-0000-0000-000000000000',
            'backupeligible' => 0,
            'timecreated' => time(),
            'timelastused' => 0,
        ]);
        $node = $findotherlink();
        $this->assertNotNull($node);
        $this->assertSame('/user/passkeys.php?id=' . $other->id, $node->action->out_as_local_url(false));
    }
}
