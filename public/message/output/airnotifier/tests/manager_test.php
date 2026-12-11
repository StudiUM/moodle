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

namespace message_airnotifier;

use message_airnotifier_manager;

/**
 * Unit tests for message_airnotifier_manager.
 *
 * @package     message_airnotifier
 * @category    test
 * @copyright   2020 Juan Leyva <juan@moodle.com>
 * @license     http://www.gnu.org/copyleft/gpl.html GNU Public License
 */
#[\PHPUnit\Framework\Attributes\CoversClass(message_airnotifier_manager::class)]
final class manager_test extends \advanced_testcase {

    /** Test check_configuration by default **/
    public function test_check_configuration_default(): void {
        global $CFG;
        $this->resetAfterTest(true);

        $manager = new message_airnotifier_manager();

        // Mock server responses.
        $CFG->airnotifierurl = 'localhost';
        \curl::mock_response(json_encode(['error' => 'Invalid access key']));  // Mock request to check access key.
        $checks = $manager->check_configuration();

        $this->assertEquals(\core\check\result::OK, $checks[0]->get_status());   // Mobile service enabled.
        $this->assertEquals(\core\check\result::OK, $checks[1]->get_status());   // Message output not disabled in config.php.
        $this->assertEquals(\core\check\result::OK, $checks[2]->get_status());   // Mobile notifications enabled.
        $this->assertEquals(\core\check\result::ERROR, $checks[3]->get_status());    // Airnotifier NOT configured, missing key.
        $this->assertEquals(\core\check\result::OK, $checks[4]->get_status());   // Airnotifier URL available.
        $this->assertEquals(\core\check\result::ERROR, $checks[5]->get_status());    // Missing access key.
        $this->assertEquals(\core\check\result::ERROR, $checks[7]->get_status());  // No registered devices yet.
    }

    /** Test check_configuration with token **/
    public function test_check_configuration_with_token(): void {
        global $CFG;
        $this->resetAfterTest(true);

        $manager = new message_airnotifier_manager();

        // Mock server responses.
        $CFG->airnotifierurl = 'localhost';
        \curl::mock_response(json_encode(['status' => 'ok']));   // Mock first request to check URL.
        \curl::mock_response(json_encode(['error' => 'Invalid access key']));  // Mock second request to check acces key.
        $CFG->airnotifieraccesskey = 'test';    // For enabling Airnotifier.
        $checks = $manager->check_configuration();

        $this->assertEquals(\core\check\result::OK, $checks[0]->get_status());   // Mobile service enabled.
        $this->assertEquals(\core\check\result::OK, $checks[1]->get_status());   // Message output not disabled in config.php.
        $this->assertEquals(\core\check\result::OK, $checks[2]->get_status());   // Mobile notifications enabled.
        $this->assertEquals(\core\check\result::OK, $checks[3]->get_status());    // Airnotifier configured.
        $this->assertEquals(\core\check\result::OK, $checks[4]->get_status());   // Airnotifier URL available.
        // The original function fourth check (access key valid in the remote Airnotifier server) is not mockable.
        $this->assertEquals(\core\check\result::ERROR, $checks[6]->get_status());  // No registered devices yet.
    }

    /** Test check_configuration bad settings **/
    public function test_check_configuration_incorrect_settings(): void {
        global $CFG;
        $this->resetAfterTest(true);

        $manager = new message_airnotifier_manager();

        // Mock server responses.
        $CFG->airnotifierurl = 'localhost';
        \curl::mock_response(json_encode(['status' => 'ok']));   // Mock first request to check URL.
        \curl::mock_response(json_encode(['error' => 'Invalid access key']));  // Mock second request to check acces key.
        $CFG->airnotifieraccesskey = 'test';    // For enabling Airnotifier.
        $CFG->airnotifierappname .= ' ';

        $CFG->noemailever = true;
        $checks = $manager->check_configuration();

        $this->assertEquals(\core\check\result::OK, $checks[0]->get_status());   // Mobile service enabled.
        $this->assertEquals(\core\check\result::CRITICAL, $checks[1]->get_status());   // Message output disabled in config.php.
        $this->assertEquals(\core\check\result::OK, $checks[2]->get_status());   // Mobile notifications enabled.
        $this->assertEquals(\core\check\result::OK, $checks[3]->get_status());    // Airnotifier configured.
        $this->assertEquals(\core\check\result::ERROR, $checks[4]->get_status());   // Airnotifier URL available.
        $this->assertEquals(\core\check\result::OK, $checks[5]->get_status());   // Invalid setting (empty space).
        // The original function fifth check (access key valid in the remote Airnotifier server) is not mockable.
        $this->assertEquals(\core\check\result::ERROR, $checks[7]->get_status());  // No registered devices yet.
    }

    /**
     * Test the user devices check of check_configuration with several comma separated mobile app ids.
     */
    public function test_check_configuration_multiple_mobile_appids(): void {
        global $CFG, $DB;
        $this->resetAfterTest(true);

        $manager = new message_airnotifier_manager();
        $CFG->airnotifierurl = 'localhost';
        $CFG->airnotifiermobileappname = 'com.moodle.moodlemobile,com.example.app';

        // The user devices check is the last one returned.
        $getdevicesstatus = function () use ($manager): string {
            \curl::mock_response(json_encode(['error' => 'Invalid access key']));
            $checks = $manager->check_configuration();
            return end($checks)->get_status();
        };

        // No devices registered.
        $this->assertEquals(\core\check\result::ERROR, $getdevicesstatus());

        // Recent device registered with the second app id.
        $user = $this->getDataGenerator()->create_user();
        $deviceid = $DB->insert_record('user_devices', [
            'userid' => $user->id,
            'appid' => 'com.example.app',
            'platform' => 'ios',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $this->assertEquals(\core\check\result::OK, $getdevicesstatus());

        // Device not modified for more than 4 weeks.
        $DB->set_field('user_devices', 'timemodified', time() - (WEEKSECS * 4) - DAYSECS, ['id' => $deviceid]);
        $this->assertEquals(\core\check\result::ERROR, $getdevicesstatus());

        // Recent device registered with the first app id.
        $DB->set_field('user_devices', 'appid', 'com.moodle.moodlemobile', ['id' => $deviceid]);
        $DB->set_field('user_devices', 'timemodified', time(), ['id' => $deviceid]);
        $this->assertEquals(\core\check\result::OK, $getdevicesstatus());

        // Recent device whose app id is not in the setting.
        $DB->set_field('user_devices', 'appid', 'com.other.app', ['id' => $deviceid]);
        $this->assertEquals(\core\check\result::ERROR, $getdevicesstatus());

        // Setting containing only separators and spaces does not fail.
        $DB->set_field('user_devices', 'appid', 'com.example.app', ['id' => $deviceid]);
        $CFG->airnotifiermobileappname = ' , ';
        $this->assertEquals(\core\check\result::ERROR, $getdevicesstatus());

        // Spaces and empty values in the setting are ignored.
        $CFG->airnotifiermobileappname = 'com.moodle.moodlemobile, com.example.app,,';
        $this->assertEquals(\core\check\result::OK, $getdevicesstatus());
    }

    /** Test has_enabled_devices **/
    public function test_has_enabled_devices(): void {
        global $CFG, $DB, $USER;
        $this->resetAfterTest(true);

        $CFG->airnotifieraccesskey = 'test';    // For mocking the request.
        $manager = new message_airnotifier_manager();

        // No devices yet for current user.
        $this->assertFalse($manager->has_enabled_devices($CFG->airnotifiermobileappname));

        // Add devices.
        \curl::mock_response(json_encode(['status' => 'ok']));
        $DB->insert_record('user_devices',
            ['userid' => $USER->id, 'appid' => $CFG->airnotifiermobileappname, 'platform' => 'ios',
            'timecreated' => time(), 'timemodified' => time()]);
        $this->assertTrue($manager->has_enabled_devices($CFG->airnotifiermobileappname));
    }

    /**
     * Register a device for a user and make it known by Airnotifier.
     *
     * @param int $userid the user id
     * @param string $appid the app unique identifier the device is registered with
     * @param int $enable whether the device is enabled in Airnotifier
     * @return int the user device id
     */
    private function add_device(int $userid, string $appid, int $enable = 1): int {
        global $DB;

        $userdeviceid = $DB->insert_record('user_devices', [
            'userid' => $userid,
            'appid' => $appid,
            'platform' => 'ios',
            'pushid' => 'pushid' . $userid . $appid,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $DB->insert_record('message_airnotifier_devices', ['userdeviceid' => $userdeviceid, 'enable' => $enable]);
        return $userdeviceid;
    }

    /**
     * Test get_mobile_app_ids.
     *
     * @param string|null $setting the setting value
     * @param string[] $expected the expected list of app ids
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('get_mobile_app_ids_provider')]
    public function test_get_mobile_app_ids(?string $setting, array $expected): void {
        $manager = new message_airnotifier_manager();
        $this->assertSame($expected, $manager->get_mobile_app_ids($setting));
    }

    /**
     * Data provider for test_get_mobile_app_ids.
     *
     * @return array
     */
    public static function get_mobile_app_ids_provider(): array {
        return [
            'Single id' => ['com.moodle.moodlemobile', ['com.moodle.moodlemobile']],
            'Two ids' => ['com.moodle.moodlemobile,com.example.app', ['com.moodle.moodlemobile', 'com.example.app']],
            'Spaces and empty values' => [' com.moodle.moodlemobile , ,com.example.app,, ', [
                'com.moodle.moodlemobile',
                'com.example.app',
            ]],
            'Duplicates' => ['com.example.app,com.example.app', ['com.example.app']],
            'Only separators' => [' , ,', []],
            'Empty string' => ['', []],
            'Null' => [null, []],
        ];
    }

    /**
     * Test get_user_devices with several comma separated mobile app ids.
     */
    public function test_get_user_devices_multiple_appids(): void {
        $this->resetAfterTest(true);

        $manager = new message_airnotifier_manager();
        $user = $this->getDataGenerator()->create_user();
        $otheruser = $this->getDataGenerator()->create_user();
        $nodevicesuser = $this->getDataGenerator()->create_user();

        $this->add_device($user->id, 'com.moodle.moodlemobile');
        $this->add_device($user->id, 'com.example.app');
        $this->add_device($user->id, 'com.other.app');
        $this->add_device($otheruser->id, 'com.example.app');

        $getappids = function (string $setting, int $userid) use ($manager): array {
            $appids = array_map(fn($device) => $device->appid, $manager->get_user_devices($setting, $userid));
            sort($appids);
            return $appids;
        };

        // Devices registered with any of the app ids are returned, but only for the given user.
        $this->assertSame(
            ['com.example.app', 'com.moodle.moodlemobile'],
            $getappids('com.moodle.moodlemobile,com.example.app', $user->id),
        );
        $devices = $manager->get_user_devices('com.moodle.moodlemobile,com.example.app', $otheruser->id);
        $this->assertCount(1, $devices);
        $this->assertEquals('com.example.app', reset($devices)->appid);

        // A device registered with the second app id only is found.
        $this->assertSame(['com.example.app'], $getappids('com.unknown.app,com.example.app', $user->id));
        $this->assertSame(['com.example.app'], $getappids('com.example.app', $user->id));

        // A single app id still works.
        $this->assertSame(['com.moodle.moodlemobile'], $getappids('com.moodle.moodlemobile', $user->id));

        // User without devices.
        $this->assertSame([], $getappids('com.moodle.moodlemobile,com.example.app', $nodevicesuser->id));

        // Unknown app ids.
        $this->assertSame([], $getappids('com.unknown.app,com.unknown.other', $user->id));

        // Spaces and empty values are ignored.
        $this->assertSame(
            ['com.example.app', 'com.moodle.moodlemobile'],
            $getappids(' com.moodle.moodlemobile , ,com.example.app,, ', $user->id),
        );

        // Empty values only: no devices and no invalid query.
        $this->assertSame([], $getappids('', $user->id));
        $this->assertSame([], $getappids(' , ', $user->id));
    }

    /**
     * Test has_enabled_devices with several comma separated mobile app ids.
     */
    public function test_has_enabled_devices_multiple_appids(): void {
        $this->resetAfterTest(true);

        $manager = new message_airnotifier_manager();
        $user = $this->getDataGenerator()->create_user();
        $disableduser = $this->getDataGenerator()->create_user();
        $nodevicesuser = $this->getDataGenerator()->create_user();

        // Enabled device registered with the second app id.
        $this->add_device($user->id, 'com.example.app');
        // Disabled device registered with the second app id.
        $this->add_device($disableduser->id, 'com.example.app', 0);

        $this->assertTrue($manager->has_enabled_devices('com.moodle.moodlemobile,com.example.app', $user->id));
        $this->assertTrue($manager->has_enabled_devices(' com.moodle.moodlemobile , com.example.app,, ', $user->id));
        $this->assertTrue($manager->has_enabled_devices('com.example.app', $user->id));

        // Unknown app ids.
        $this->assertFalse($manager->has_enabled_devices('com.unknown.app,com.unknown.other', $user->id));
        $this->assertFalse($manager->has_enabled_devices('com.moodle.moodlemobile', $user->id));

        // Disabled device.
        $this->assertFalse($manager->has_enabled_devices('com.moodle.moodlemobile,com.example.app', $disableduser->id));

        // User without devices.
        $this->assertFalse($manager->has_enabled_devices('com.moodle.moodlemobile,com.example.app', $nodevicesuser->id));

        // Empty values only.
        $this->assertFalse($manager->has_enabled_devices('', $user->id));
        $this->assertFalse($manager->has_enabled_devices(' , ', $user->id));
    }
}
