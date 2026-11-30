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

namespace local_ubionai\event;

/**
 * Event fired when the UBION AI per-user web service creates a badge definition.
 *
 * The badge is always created as a draft; no award happens through the web service.
 * The standard badge events already record the creation itself; this event adds the
 * agent provenance (tool name, argument hash, request id) without recording any
 * argument value, so badge names and criteria never land in the logs.
 *
 * @package    local_ubionai
 * @copyright  2026 scottnaddle
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class badge_write_audited extends \core\event\base {
    /**
     * Initialise the event data.
     */
    protected function init(): void {
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'badge';
    }

    /**
     * Create the event from the created badge.
     *
     * @param \context $context course context of the created badge
     * @param int $objectid badge id
     * @param string $tool external function name, e.g. local_ubionai_create_badge
     * @param string $arghash sha256 hex of the canonicalised argument JSON (no values in clear)
     * @param string $requestid caller request id, or '' when the request did not carry one
     * @return self
     */
    public static function create_from_badge(
        \context $context,
        int $objectid,
        string $tool,
        string $arghash,
        string $requestid = ''
    ): self {
        return static::create([
            'context' => $context,
            'objectid' => $objectid,
            'other' => [
                'tool' => $tool,
                'arghash' => $arghash,
                'requestid' => $requestid,
            ],
        ]);
    }

    /**
     * Get the event name.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('event_badge_write_audited', 'local_ubionai');
    }

    /**
     * Get the event description.
     *
     * @return string|null
     */
    public function get_description(): ?string {
        return get_string('event_badge_write_audited_desc', 'local_ubionai', (object) [
            'tool' => $this->other['tool'],
            'badgeid' => $this->objectid,
        ]);
    }

    /**
     * Validate the extra data.
     *
     * @throws \coding_exception
     */
    protected function validate_data(): void {
        parent::validate_data();
        foreach (['tool', 'arghash', 'requestid'] as $key) {
            if (!isset($this->other[$key])) {
                throw new \coding_exception("The 'other' data must contain the '{$key}' key.");
            }
        }
        if (!preg_match('/^[0-9a-f]{64}$/', (string) $this->other['arghash'])) {
            throw new \coding_exception('The arghash must be a sha256 hex string.');
        }
    }
}
