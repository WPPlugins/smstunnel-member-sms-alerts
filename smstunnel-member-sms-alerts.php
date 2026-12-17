<?php
/**
 * Plugin Name: SMSTunnel Member SMS Alerts
 * Plugin URI: https://smstunnel.io/wordpress/
 * Description: Text WP-Members members when they register, when their account is approved or deactivated, or when a membership is set, and yourself when someone registers, through your own phone via SMSTunnel. Optional end-to-end encryption.
 * Version: 1.0.0
 * Author: SMSTunnel.io
 * Author URI: https://smstunnel.io
 * Text Domain: smstunnel-member-sms-alerts
 * Domain Path: /languages
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: wp-members, smstunnel
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @author NARBOWEB SRL <support@smstunnel.io>
 * @copyright 2024-2026 NARBOWEB SRL
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SMSTUNNEL_MSA_VERSION', '1.0.0');
define('SMSTUNNEL_MSA_OPTION', 'smstunnel_msa_settings');

/** The last texts, sent or not, shown on the settings screen. Never the words of a text. */
define('SMSTUNNEL_MSA_LOG_OPTION', 'smstunnel_msa_last_texts');

/** Members texted in the last 24 hours after something a visitor did (a registration). */
define('SMSTUNNEL_MSA_RECENT_OPTION', 'smstunnel_msa_recent');

/** Per member: how many texts of each kind were handed to SMSTunnel, which makes each text's request key. */
define('SMSTUNNEL_MSA_LEDGER_META', 'smstunnel_msa_texts');

/** Entries kept in the list of last texts. */
define('SMSTUNNEL_MSA_LOG_SIZE', 30);

/** One request that changes more members than this (an action on several users selected at once, an import) texts none of them. */
define('SMSTUNNEL_MSA_MAX_MEMBERS', 10);

/** Members texted per hour after something a visitor did. */
define('SMSTUNNEL_MSA_VISITOR_MEMBERS_PER_HOUR', 20);

/** Owner numbers. */
define('SMSTUNNEL_MSA_MAX_OWNER_NUMBERS', 3);

/** Longest text handed to SMSTunnel, in characters. */
define('SMSTUNNEL_MSA_MAX_LENGTH', 1600);

/**
 * Shared recipient validation.
 *
 * Registration forms take public input, so a number is never trusted as-is:
 * premium-rate numbers are how a public form becomes someone else's revenue.
 */
if (!function_exists('smstunnel_satellite_validate_recipient')) {
    function smstunnel_satellite_validate_recipient($phone) {
        $phone = is_string($phone) ? trim($phone) : '';
        if ($phone === '') {
            return '';
        }

        if (function_exists('smstunnel_sanitize_recipient')) {
            return smstunnel_sanitize_recipient($phone);
        }

        if (function_exists('smstunnel_validate_e164')) {
            if (!smstunnel_validate_e164($phone)) {
                return '';
            }
        } elseif (!preg_match('/^\+[1-9]\d{6,14}$/', $phone)) {
            return '';
        }

        if (function_exists('smstunnel_is_premium_number') && smstunnel_is_premium_number($phone)) {
            return '';
        }

        return $phone;
    }
}

class SMSTunnel_Member_SMS_Alerts {

    private static $instance = null;

    /** Texts waiting for the end of the request: "user ID:event" => details. */
    private $queue = array();

    /** What a member's "active" flag was before WP-Members last saved it in this request: user ID => value. */
    private $old_active = array();

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('admin_menu', array($this, 'add_menu_page'), 15);
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_notices', array($this, 'dependency_notice'));
        add_filter('plugin_row_meta', array($this, 'add_play_badge_to_plugin_row'), 10, 2);
        add_action('admin_post_smstunnel_msa_clear_log', array($this, 'clear_log'));

        // WP-Members 3.5.8.3, includes/class-wp-members-user.php, post_register_data(): on WordPress's
        // user_register at priority 9, after register_finalize() (priority 5) saved the form's fields,
        // for every new user. wpmem_is_reg_type('wpmem') says whether WP-Members' own form made it.
        add_action('wpmem_post_register_data', array($this, 'on_registered'), 10, 1);

        // WP-Members 3.5.8.3, includes/api/api-users.php: the last line of wpmem_activate_user() and of
        // wpmem_deactivate_user(), after the "active" user meta is saved (1 or 0). WP-Members fires
        // them without looking at what the flag was, so the value before is noted here, from
        // WordPress's own filter on the way to saving that meta. Nothing is changed by it.
        add_filter('update_user_metadata', array($this, 'note_old_active'), 10, 3);
        add_action('wpmem_user_activated', array($this, 'on_activated'), 10, 1);
        add_action('wpmem_user_deactivated', array($this, 'on_deactivated'), 10, 1);

        // WP-Members 3.5.8.3, includes/class-wp-members-user.php, set_user_product(): after a
        // membership (and its expiration date, if it has one) is saved for a user.
        add_action('wpmem_user_product_set', array($this, 'on_membership_set'), 10, 3);

        add_action('shutdown', array($this, 'send_queued'));
    }

    // ─────────────────────────── Settings ───────────────────────────

    /** Texts to the member, in the order of the settings screen. */
    private static function member_events() {
        return array('welcome', 'pending', 'approved', 'deactivated', 'membership');
    }

    /** Texts to the site owner. */
    private static function owner_events() {
        return array('new_member', 'review');
    }

    public static function default_settings() {
        return array(
            'phone_field'      => 'billing_phone',
            'welcome_on'       => 'no',
            'welcome_text'     => __('Hi {first_name}, thanks for registering at {site_name}.', 'smstunnel-member-sms-alerts'),
            'pending_on'       => 'no',
            'pending_text'     => __('Hi {first_name}, thanks for registering at {site_name}. Your account is waiting for approval.', 'smstunnel-member-sms-alerts'),
            'approved_on'      => 'no',
            'approved_text'    => __('Hi {first_name}, your {site_name} account is approved. Log in: {login_url}', 'smstunnel-member-sms-alerts'),
            'deactivated_on'   => 'no',
            'deactivated_text' => __('Hi {first_name}, your {site_name} account has been deactivated.', 'smstunnel-member-sms-alerts'),
            'membership_on'    => 'no',
            'membership_text'  => __('Hi {first_name}, your {membership} membership at {site_name} is active. {valid_until}', 'smstunnel-member-sms-alerts'),
            'owner_numbers'    => '',
            'new_member_on'    => 'no',
            'new_member_text'  => __('New member on {site_name}: {display_name} ({email}).', 'smstunnel-member-sms-alerts'),
            'review_on'        => 'no',
            'review_text'      => __('{display_name} ({email}) registered on {site_name} and is waiting for your approval: {review_url}', 'smstunnel-member-sms-alerts'),
        );
    }

    public static function get_settings() {
        $saved = get_option(SMSTUNNEL_MSA_OPTION, array());
        return wp_parse_args(is_array($saved) ? $saved : array(), self::default_settings());
    }

    public function register_settings() {
        register_setting(
            'smstunnel_msa_group',
            SMSTUNNEL_MSA_OPTION,
            array('sanitize_callback' => array($this, 'sanitize_settings'))
        );
    }

    public function sanitize_settings($input) {
        $out = self::default_settings();
        if (!is_array($input)) {
            return $out;
        }

        foreach (array_merge(self::member_events(), self::owner_events()) as $event) {
            $out[$event . '_on'] = (isset($input[$event . '_on']) && $input[$event . '_on'] === 'yes') ? 'yes' : 'no';

            if (isset($input[$event . '_text']) && is_string($input[$event . '_text'])) {
                $text = sanitize_textarea_field($input[$event . '_text']);
                // An empty message would send nothing at all; keep the default one instead.
                if (trim($text) !== '') {
                    $out[$event . '_text'] = $text;
                }
            }
        }

        // The field holding the member's number: one from the list, or a key typed in.
        $field = isset($input['phone_field']) && is_string($input['phone_field']) ? $input['phone_field'] : '';
        if ('__other' === $field) {
            $field = isset($input['phone_field_other']) && is_string($input['phone_field_other']) ? trim($input['phone_field_other']) : '';
        }
        if (self::valid_field_key($field)) {
            $out['phone_field'] = $field;
        } else {
            $previous = self::get_settings();
            $out['phone_field'] = $previous['phone_field'];
            self::settings_error('phone_field', __('The field key can only have letters, digits, "_" and "-". The previous field is kept.', 'smstunnel-member-sms-alerts'));
        }

        // Your numbers: kept as typed, so they can be corrected, but each one that cannot be
        // texted is pointed out now instead of failing silently later.
        $lines = isset($input['owner_numbers']) && is_string($input['owner_numbers']) ? self::split_numbers(sanitize_textarea_field($input['owner_numbers'])) : array();
        if (count($lines) > SMSTUNNEL_MSA_MAX_OWNER_NUMBERS) {
            $lines = array_slice($lines, 0, SMSTUNNEL_MSA_MAX_OWNER_NUMBERS);
            /* translators: %d: how many numbers are kept */
            self::settings_error('owner_numbers_count', sprintf(__('Up to %d numbers are kept; the others were left out.', 'smstunnel-member-sms-alerts'), SMSTUNNEL_MSA_MAX_OWNER_NUMBERS));
        }
        foreach ($lines as $i => $line) {
            list($number) = self::recipient($line);
            if ($number === '') {
                /* translators: %s: a number as typed */
                self::settings_error('owner_number_' . $i, sprintf(__('%s cannot be texted. Write it with the country code, for example +40712345678. It gets no texts until it is corrected.', 'smstunnel-member-sms-alerts'), $line));
            }
        }
        $out['owner_numbers'] = implode("\n", $lines);

        return $out;
    }

    /**
     * Shows a message after saving, once: WordPress runs this sanitizing twice when the option is
     * first created.
     *
     * @param string $code    Message code.
     * @param string $message Message.
     */
    private static function settings_error($code, $message) {
        foreach (get_settings_errors(SMSTUNNEL_MSA_OPTION) as $error) {
            if (isset($error['code']) && $error['code'] === $code) {
                return;
            }
        }
        add_settings_error(SMSTUNNEL_MSA_OPTION, $code, $message);
    }

    /**
     * Whether a user meta key is acceptable as the phone field.
     *
     * @param string $key Key.
     * @return bool
     */
    private static function valid_field_key($key) {
        return is_string($key) && preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $key) === 1;
    }

    /**
     * The owner's numbers as typed, one per line (commas and semicolons also separate them).
     *
     * @param string $value Setting.
     * @return string[]
     */
    private static function split_numbers($value) {
        $lines = preg_split('/[\r\n,;]+/', (string) $value);
        $lines = array_map('trim', is_array($lines) ? $lines : array());
        return array_values(array_filter($lines, 'strlen'));
    }

    // ─────────────────────────── Dependencies ───────────────────────────

    private static function wpm_active() {
        return function_exists('wpmem_is_enabled') && function_exists('wpmem_is_reg_type');
    }

    /** Whether one of WP-Members' own settings (Moderate registration, Enable memberships) is on. */
    private static function wpm_setting($name) {
        return self::wpm_active() && isset($GLOBALS['wpmem']) && is_object($GLOBALS['wpmem']) && wpmem_is_enabled($name);
    }

    private static function core_active() {
        return function_exists('smstunnel_send_sms');
    }

    /** Whether the SMSTunnel plugin is linked to an account (it keeps an API key once the phone is linked). */
    private static function core_linked() {
        return self::core_active() && '' !== trim((string) get_option('smstunnel_api_key', ''));
    }

    public function dependency_notice() {
        // Only the people who can install and activate the missing plugins need these notices.
        if (!current_user_can('activate_plugins')) {
            return;
        }

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen) {
            return;
        }

        // Without the core plugin this page has no menu entry, so the missing-core
        // notice also has to show on the Plugins screen to be seen at all.
        $own_screen = strpos($screen->id, 'smstunnel-member-sms-alerts') !== false;
        if (!$own_screen && 'plugins' !== $screen->id) {
            return;
        }

        if (!self::core_active()) {
            echo '<div class="notice notice-error"><p>';
            echo wp_kses_post(__('<strong>SMSTunnel Member SMS Alerts</strong> requires the <strong>SMSTunnel</strong> plugin to be installed and active.', 'smstunnel-member-sms-alerts'));
            echo '</p>';
            echo wp_kses_post(self::app_note());
            echo '</div>';
        }

        if (!self::wpm_active()) {
            echo '<div class="notice notice-warning"><p>';
            echo wp_kses_post(__('<strong>SMSTunnel Member SMS Alerts</strong> requires the <strong>WP-Members</strong> plugin (3.5 or later) to be installed and active. Texts are paused until it is.', 'smstunnel-member-sms-alerts'));
            echo '</p></div>';
        }
    }

    /**
     * Official Google Play badge, linked to the SMSTunnel app.
     *
     * The image ships with the plugin, so nothing is loaded from a remote host.
     *
     * @param int $height Badge height in pixels.
     * @return string Escaped HTML.
     */
    private static function play_badge($height = 48) {
        $height = (int) $height;

        return '<a href="' . esc_url('https://play.google.com/store/apps/details?id=io.smstunnel.app') . '" target="_blank" rel="noopener noreferrer">'
            . '<img src="' . esc_url(plugins_url('images/google-play-badge.png', __FILE__)) . '"'
            . ' alt="' . esc_attr__('Get it on Google Play', 'smstunnel-member-sms-alerts') . '"'
            . ' width="' . (int) round($height * 646 / 250) . '" height="' . $height . '">'
            . '</a>';
    }

    /**
     * Short note about the phone app, followed by the badge.
     *
     * @return string Escaped HTML.
     */
    private static function app_note() {
        return '<p>' . esc_html__('You also need the SMSTunnel app on your phone.', 'smstunnel-member-sms-alerts') . ' ' . self::play_badge() . '</p>';
    }

    /**
     * Add the Google Play badge to this plugin's row on the Plugins page.
     *
     * @param string[] $links Links in the plugin row.
     * @param string   $file  Basename of the plugin in this row.
     * @return string[] Links in the plugin row.
     */
    public function add_play_badge_to_plugin_row($links, $file) {
        if (plugin_basename(__FILE__) === $file) {
            $links[] = self::play_badge(28);
        }
        return $links;
    }

    // ─────────────────────────── WP-Members events ───────────────────────────

    /**
     * wpmem_post_register_data: a user was just created.
     *
     * Only registrations made on WP-Members' own form count, the same ones WP-Members e-mails about
     * (its register_email_to_user() and register_email_to_admin()): not users you add in wp-admin,
     * and not WordPress's or another plugin's registration form.
     *
     * @param array $post_data The registration data, with the new user's ID.
     */
    public function on_registered($post_data) {
        $user_id = (is_array($post_data) && isset($post_data['ID'])) ? (int) $post_data['ID'] : 0;
        if (!$user_id || !self::wpm_active() || !wpmem_is_reg_type('wpmem')) {
            return;
        }
        // With WP-Members' "Moderate registration" on, the new account waits for approval.
        $moderated = self::wpm_setting('mod_reg');
        $this->queue_member($user_id, $moderated ? 'pending' : 'welcome');
        $this->queue_owner($user_id, $moderated ? 'review' : 'new_member');
    }

    /**
     * WordPress's update_user_metadata filter: notes what "active" was before it is saved again.
     *
     * @param null|bool $check    Returned as it came: this never stops or changes the saving.
     * @param int       $user_id  User.
     * @param string    $meta_key Meta key.
     * @return null|bool
     */
    public function note_old_active($check, $user_id = 0, $meta_key = '') {
        if ('active' === $meta_key && $user_id) {
            $old = get_user_meta((int) $user_id, 'active', true);
            $this->old_active[(int) $user_id] = is_scalar($old) ? (string) $old : '';
        }
        return $check;
    }

    /**
     * wpmem_user_activated: the account was approved (Activate on the Users screen or on the user's
     * profile), or activated again after being deactivated. Nothing for an account that already was active.
     *
     * @param int $user_id Member.
     */
    public function on_activated($user_id) {
        $user_id = (int) $user_id;
        if (isset($this->old_active[$user_id]) && '1' === $this->old_active[$user_id]) {
            return;
        }
        $this->queue_member($user_id, 'approved');
    }

    /**
     * wpmem_user_deactivated: only an account that was active gets the text. WP-Members also fires
     * this for an account that still waits for approval, or is already deactivated.
     *
     * @param int $user_id Member.
     */
    public function on_deactivated($user_id) {
        $user_id = (int) $user_id;
        $was_active = isset($this->old_active[$user_id]) && '1' === $this->old_active[$user_id];
        $this->queue_member($user_id, 'deactivated', $was_active ? '' : 'not_active');
    }

    /**
     * wpmem_user_product_set: a membership was given to a user, or renewed.
     *
     * Not during a registration (a default membership, or one chosen on the form): the registration
     * has its own text.
     *
     * @param int    $user_id    Member.
     * @param string $membership The membership's key (the slug of the WP-Members membership).
     * @param mixed  $new_value  true, or the time it expires.
     */
    public function on_membership_set($user_id, $membership = '', $new_value = true) {
        $user_id = (int) $user_id;
        if (!is_string($membership) || $membership === '' || doing_action('user_register')) {
            return;
        }
        $settings = self::get_settings();
        if (!$user_id || $settings['membership_on'] !== 'yes') {
            return;
        }
        $key = $user_id . ':membership';
        if (!isset($this->queue[$key])) {
            $this->queue[$key] = array('user_id' => $user_id, 'event' => 'membership', 'visitor' => self::by_visitor(), 'memberships' => array());
        }
        // The same membership set twice in a request counts once, with its last value.
        $this->queue[$key]['memberships'][$membership] = $new_value;
    }

    private function queue_member($user_id, $event, $skip = '') {
        $settings = self::get_settings();
        if (!$user_id || $settings[$event . '_on'] !== 'yes') {
            return;
        }
        // One text per member and event in a request, whatever WP-Members fires.
        if (!isset($this->queue[$user_id . ':' . $event])) {
            $this->queue[$user_id . ':' . $event] = array('user_id' => $user_id, 'event' => $event, 'visitor' => self::by_visitor(), 'skip' => $skip);
        }
    }

    private function queue_owner($user_id, $event) {
        $settings = self::get_settings();
        if (!$user_id || $settings[$event . '_on'] !== 'yes') {
            return;
        }
        if (!isset($this->queue[$user_id . ':' . $event])) {
            $this->queue[$user_id . ':' . $event] = array('user_id' => $user_id, 'event' => $event, 'visitor' => self::by_visitor(), 'owner' => true);
        }
    }

    /**
     * Whether a visitor's action (a registration) caused the text, rather than an administrator.
     *
     * @return bool
     */
    private static function by_visitor() {
        return !current_user_can('edit_users');
    }

    // ─────────────────────────── Sending ───────────────────────────

    /**
     * Sends the texts noted during the request, once it is over and every change is saved.
     *
     * Each text is tried once: a text that fails is listed with the reason and not tried again.
     */
    public function send_queued() {
        if (empty($this->queue)) {
            return;
        }
        $queue = $this->queue;
        $this->queue = array();

        // A request that changes many members (an action on several selected users, an import) texts none of them:
        // the texts are about one member's own account, never a message to many members at once.
        $members = array();
        foreach ($queue as $item) {
            if (empty($item['owner'])) {
                $members[$item['user_id']] = true;
            }
        }
        if (count($members) > SMSTUNNEL_MSA_MAX_MEMBERS) {
            self::log(array('e' => 'many', 'u' => 0, 'r' => 'too_many', 'x' => (string) count($members)));
            foreach ($queue as $key => $item) {
                if (empty($item['owner'])) {
                    unset($queue[$key]);
                }
            }
        }

        $settings = self::get_settings();
        foreach ($queue as $item) {
            if (!empty($item['owner'])) {
                $this->send_to_owner($item, $settings);
            } else {
                $this->send_to_member($item, $settings);
            }
        }
    }

    /**
     * Whether what a text speaks of is still what is saved at the end of the request.
     *
     * @param array $item Queued text.
     * @return bool
     */
    private static function still_true($item) {
        $user_id = (int) $item['user_id'];
        $active = get_user_meta($user_id, 'active', true);
        $active = is_scalar($active) ? (string) $active : '';
        switch ($item['event']) {
            case 'approved':
                return '1' === $active;
            case 'deactivated':
                return '0' === $active;
            case 'pending':
                return '1' !== $active;
            case 'membership':
                foreach (array_keys($item['memberships']) as $membership) {
                    if (!get_user_meta($user_id, '_wpmem_products_' . $membership, true)) {
                        return false;
                    }
                }
                return true;
        }
        return true;
    }

    private function send_to_member($item, $settings) {
        $user_id = (int) $item['user_id'];
        $event = $item['event'];
        $entry = array('e' => $event, 'u' => $user_id, 'to' => 'member');

        if (!empty($item['skip'])) {
            self::log($entry + array('r' => $item['skip']));
            return;
        }

        $user = get_userdata($user_id);
        if (!$user || !self::still_true($item)) {
            self::log($entry + array('r' => 'changed'));
            return;
        }

        // A membership text is for a member who can log in: not for an account that waits for
        // approval or is deactivated while WP-Members moderates registrations.
        if ('membership' === $event && self::wpm_setting('mod_reg') && '1' !== (string) get_user_meta($user_id, 'active', true)) {
            self::log($entry + array('r' => 'not_active'));
            return;
        }

        if (!self::core_active()) {
            self::log($entry + array('r' => 'no_core'));
            return;
        }
        if (!self::core_linked()) {
            self::log($entry + array('r' => 'not_linked'));
            return;
        }

        list($number, $why) = self::recipient(self::member_phone($user_id, $settings['phone_field']));
        if ($number === '') {
            self::log($entry + array('r' => $why, 'x' => $settings['phone_field']));
            return;
        }
        $entry['n'] = self::mask($number);

        if (!empty($item['visitor'])) {
            $limit = self::visitor_limit($user_id, $number);
            if ($limit !== '') {
                self::log($entry + array('r' => $limit));
                return;
            }
        }

        $memberships = isset($item['memberships']) && is_array($item['memberships']) ? $item['memberships'] : array();
        $message = self::render($settings[$event . '_text'], self::member_placeholders($user, $memberships));
        if ($message === '') {
            self::log($entry + array('r' => 'empty'));
            return;
        }

        // A second text of the same kind for this member (approved again after a deactivation, a
        // membership renewed) gets a new key; the same text sent twice at once by two requests gets
        // the same one.
        $ledger = get_user_meta($user_id, SMSTUNNEL_MSA_LEDGER_META, true);
        $ledger = is_array($ledger) ? $ledger : array();
        $count = isset($ledger[$event]) ? (int) $ledger[$event] : 0;
        // A registration is texted once, whatever fires again for that user later.
        if ($count > 0 && in_array($event, array('welcome', 'pending'), true)) {
            return;
        }
        $key = self::key($event, $user_id, (string) $count);
        $ledger[$event] = $count + 1;
        update_user_meta($user_id, SMSTUNNEL_MSA_LEDGER_META, $ledger);

        if (!empty($item['visitor'])) {
            self::note_visitor_text($user_id, $number);
        }

        self::log($entry + self::send($number, $message, $event, $key));
    }

    private function send_to_owner($item, $settings) {
        $user_id = (int) $item['user_id'];
        $event = $item['event'];
        $entry = array('e' => $event, 'u' => $user_id, 'to' => 'owner');

        $user = get_userdata($user_id);
        if (!$user) {
            self::log($entry + array('r' => 'changed'));
            return;
        }

        // A registration is announced once, whatever WP-Members fires later for it.
        $ledger = get_user_meta($user_id, SMSTUNNEL_MSA_LEDGER_META, true);
        $ledger = is_array($ledger) ? $ledger : array();
        if (!empty($ledger[$event])) {
            return;
        }

        if (!self::core_active()) {
            self::log($entry + array('r' => 'no_core'));
            return;
        }
        if (!self::core_linked()) {
            self::log($entry + array('r' => 'not_linked'));
            return;
        }

        $numbers = array();
        foreach (self::split_numbers($settings['owner_numbers']) as $line) {
            list($number) = self::recipient($line);
            if ($number !== '' && !in_array($number, $numbers, true)) {
                $numbers[] = $number;
            }
        }
        if (!$numbers) {
            self::log($entry + array('r' => 'no_owner_number'));
            return;
        }

        if (!empty($item['visitor'])) {
            $limit = self::visitor_limit($user_id, '');
            if ($limit !== '') {
                self::log($entry + array('r' => $limit));
                return;
            }
        }

        $message = self::render($settings[$event . '_text'], self::owner_placeholders($user));
        if ($message === '') {
            self::log($entry + array('r' => 'empty'));
            return;
        }

        $ledger[$event] = 1;
        update_user_meta($user_id, SMSTUNNEL_MSA_LEDGER_META, $ledger);
        if (!empty($item['visitor'])) {
            self::note_visitor_text($user_id, '');
        }

        foreach (array_slice($numbers, 0, SMSTUNNEL_MSA_MAX_OWNER_NUMBERS) as $number) {
            $key = self::key($event, $user_id, substr(md5($number), 0, 8));
            self::log($entry + array('n' => self::mask($number)) + self::send($number, $message, $event, $key));
        }
    }

    /**
     * Hands one text to the SMSTunnel plugin.
     *
     * @return array Log fields: 'r' (sent or failed) and, when it failed, 'x' (the reason SMSTunnel gave).
     */
    private static function send($number, $message, $event, $key) {
        $result = smstunnel_send_sms($number, $message, array(
            'source'          => 'wp-members-' . $event,
            'idempotency_key' => $key,
        ));
        // smstunnel_send_sms() answers an array with 'success' (a failed send is not a WP_Error).
        if (is_array($result) && !empty($result['success'])) {
            return array('r' => 'sent');
        }
        $error = (is_array($result) && isset($result['error']) && is_string($result['error'])) ? $result['error'] : '';
        return array('r' => 'failed', 'x' => mb_substr(sanitize_text_field($error), 0, 160));
    }

    /**
     * A key the SMSTunnel service uses to send a text only once, even if the request is repeated.
     *
     * @param string $event   Event.
     * @param int    $user_id Member.
     * @param string $part    What tells this text apart from the member's other texts of the same kind.
     * @return string
     */
    private static function key($event, $user_id, $part) {
        return 'msa-' . str_replace('_', '-', $event) . '-' . substr(md5(home_url()), 0, 10) . '-' . (int) $user_id . '-' . $part;
    }

    /**
     * Limits on texts a visitor's action causes, so a registration form cannot be used to text
     * strangers in numbers: a number gets texts for one member a day, and at most
     * SMSTUNNEL_MSA_VISITOR_MEMBERS_PER_HOUR members are texted per hour.
     *
     * @param int    $user_id Member.
     * @param string $number  Member's number ('' for a text to you).
     * @return string '' when the text may go, else the reason it may not.
     */
    private static function visitor_limit($user_id, $number) {
        $recent = self::recent();
        $hash = $number === '' ? '' : self::number_hash($number);
        $members = array();
        foreach ($recent as $row) {
            if ($hash !== '' && $row['h'] === $hash && (int) $row['u'] !== $user_id) {
                return 'number_used';
            }
            if ($row['t'] > time() - HOUR_IN_SECONDS) {
                $members[(int) $row['u']] = true;
            }
        }
        if (!isset($members[$user_id]) && count($members) >= SMSTUNNEL_MSA_VISITOR_MEMBERS_PER_HOUR) {
            return 'hourly_limit';
        }
        return '';
    }

    private static function note_visitor_text($user_id, $number) {
        $recent = self::recent();
        $recent[] = array('u' => (int) $user_id, 'h' => $number === '' ? '' : self::number_hash($number), 't' => time());
        update_option(SMSTUNNEL_MSA_RECENT_OPTION, array_slice($recent, -500), false);
    }

    /** The last 24 hours of texts caused by visitors, read from the database. */
    private static function recent() {
        wp_cache_delete(SMSTUNNEL_MSA_RECENT_OPTION, 'options');
        $recent = get_option(SMSTUNNEL_MSA_RECENT_OPTION, array());
        $out = array();
        foreach (is_array($recent) ? $recent : array() as $row) {
            if (is_array($row) && isset($row['u'], $row['h'], $row['t']) && $row['t'] > time() - DAY_IN_SECONDS) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** Numbers are kept only as a keyed hash, enough to recognise the same number again. */
    private static function number_hash($number) {
        return substr(hash_hmac('sha256', $number, wp_salt('auth')), 0, 20);
    }

    /** "+40712345678" as "+4071…678", for the list of last texts. */
    private static function mask($number) {
        return strlen($number) > 8 ? substr($number, 0, 5) . "\u{2026}" . substr($number, -3) : $number;
    }

    // ─────────────────────────── Numbers and words ───────────────────────────

    /**
     * The member's number as WP-Members saved it, from the field chosen in the settings.
     *
     * @param int    $user_id Member.
     * @param string $field   User meta key.
     * @return string
     */
    private static function member_phone($user_id, $field) {
        $value = get_user_meta($user_id, $field, true);
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * The number to text, or why there is none.
     *
     * WP-Members keeps a phone field as the member typed it. A number says its country only with
     * "+" or "00" in front; one written the national way ("0712 345 678", "202 555 0143") is
     * skipped rather than guessed, since a guess can text a stranger in another country. SMSTunnel
     * 1.0.23 and later decide the same way (smstunnel_sanitize_recipient()); checking here too keeps
     * an older SMSTunnel from adding a "+" to such a number. The rest (a valid number, not
     * premium-rate) is up to SMSTunnel.
     *
     * @param string $phone Number as typed.
     * @return array E.164 number or '', and the reason when it is ''.
     */
    private static function recipient($phone) {
        $phone = is_scalar($phone) ? trim((string) $phone) : '';
        if ($phone === '') {
            return array('', 'no_number');
        }
        $digits = (string) preg_replace('/[^0-9]/', '', $phone);
        if (preg_match('/^[^0-9]*\+/', $phone) !== 1 && strpos($digits, '00') !== 0) {
            return array('', 'no_country_code');
        }
        $number = smstunnel_satellite_validate_recipient($phone);
        if (!is_string($number) || $number === '') {
            return array('', 'not_textable');
        }
        return array($number, '');
    }

    /**
     * Text as it should read in an SMS (or in the message box, before escaping): WordPress keeps
     * names and the site name with HTML entities (&#039; &amp;), and its text sanitizing turns a
     * "<" in the message, and what follows it, into entities.
     *
     * @param mixed $value Value.
     * @return string Plain text.
     */
    private static function plain($value) {
        return html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function site_name() {
        return self::plain(get_bloginfo('name'));
    }

    /**
     * The URL of one of the pages set in WP-Members (Settings > WP-Members > Pages), or $fallback
     * when it has none.
     *
     * @param string $page     login or profile.
     * @param string $fallback URL.
     * @return string
     */
    private static function wpm_page($page, $fallback) {
        $url = '';
        if (isset($GLOBALS['wpmem']) && is_object($GLOBALS['wpmem']) && isset($GLOBALS['wpmem']->user_pages) && is_array($GLOBALS['wpmem']->user_pages) && isset($GLOBALS['wpmem']->user_pages[$page])) {
            $url = $GLOBALS['wpmem']->user_pages[$page];
        }
        return is_string($url) && $url !== '' ? $url : $fallback;
    }

    /**
     * The name of a membership, as set in WP-Members.
     *
     * @param string $membership The membership's key.
     * @return string
     */
    private static function membership_name($membership) {
        $name = function_exists('wpmem_get_membership_name') ? wpmem_get_membership_name($membership) : $membership;
        return self::plain(is_string($name) && $name !== '' ? $name : $membership);
    }

    /**
     * Placeholders of a text to a member; the URLs are worked out only if the message uses them.
     *
     * @param WP_User $user        Member.
     * @param array   $memberships Membership key => true or the time it expires (membership texts only).
     * @return array
     */
    private static function member_placeholders($user, $memberships) {
        $first = trim(self::plain(get_user_meta($user->ID, 'first_name', true)));
        $display = self::plain($user->display_name);
        $names = array();
        foreach (array_keys($memberships) as $membership) {
            $names[] = self::membership_name((string) $membership);
        }
        // "Valid until" only when the text is about one membership that expires.
        $until = '';
        if (1 === count($memberships)) {
            $expires = reset($memberships);
            if (is_numeric($expires) && (int) $expires > 1) {
                /* translators: %s: a date */
                $until = sprintf(__('Valid until %s.', 'smstunnel-member-sms-alerts'), wp_date(get_option('date_format'), (int) $expires));
            }
        }
        return array(
            '{display_name}' => $display,
            // WP-Members uses the username as the display name; the first name reads better when there is one.
            '{first_name}'   => $first !== '' ? $first : $display,
            '{username}'     => self::plain($user->user_login),
            '{membership}'   => implode(', ', $names),
            '{valid_until}'  => $until,
            '{site_name}'    => function () {
                return self::site_name();
            },
            '{login_url}'    => function () {
                return self::wpm_page('login', wp_login_url());
            },
            '{profile_url}'  => function () {
                return self::wpm_page('profile', home_url('/'));
            },
        );
    }

    /** Placeholders of a text to you. */
    private static function owner_placeholders($user) {
        $user_id = (int) $user->ID;
        $first = trim(self::plain(get_user_meta($user_id, 'first_name', true)));
        $last = trim(self::plain(get_user_meta($user_id, 'last_name', true)));
        $name = trim($first . ' ' . $last);
        return array(
            // The name typed on the form, or the display name (WP-Members uses the username for it).
            '{display_name}' => $name !== '' ? $name : self::plain($user->display_name),
            '{username}'     => self::plain($user->user_login),
            '{email}'        => (string) $user->user_email,
            '{site_name}'    => function () {
                return self::site_name();
            },
            '{edit_url}'     => function () use ($user_id) {
                return admin_url('user-edit.php?user_id=' . $user_id);
            },
            '{review_url}'   => function () {
                // WP-Members' "Pending Activation" view of the Users screen.
                return admin_url('users.php?action=show&show=notactive');
            },
        );
    }

    /**
     * Fills in the placeholders, in one pass, so a name that contains a placeholder stays as typed.
     *
     * @param string $template     Message setting.
     * @param array  $placeholders Placeholder => value, or a Closure for a value worked out only when used.
     * @return string At most SMSTUNNEL_MSA_MAX_LENGTH characters, or '' when nothing is left.
     */
    private static function render($template, $placeholders) {
        $text = preg_replace_callback(
            '/\{[a-z_]+\}/',
            function ($match) use ($placeholders) {
                if (!array_key_exists($match[0], $placeholders)) {
                    return $match[0];
                }
                $value = $placeholders[$match[0]];
                // Only this class's own closures are run; a name is never treated as a function.
                return $value instanceof Closure ? (string) $value() : (string) $value;
            },
            self::plain($template)
        );
        return trim(mb_substr(trim((string) $text), 0, SMSTUNNEL_MSA_MAX_LENGTH));
    }

    // ─────────────────────────── List of last texts ───────────────────────────

    /**
     * Adds an entry to the list of last texts: when, what, which member, the number shortened, and
     * the outcome. The words of a text are never kept.
     *
     * @param array $entry e (event), u (member), to (member or owner), n (number shortened), r (result), x (detail).
     */
    private static function log($entry) {
        wp_cache_delete(SMSTUNNEL_MSA_LOG_OPTION, 'options');
        $log = get_option(SMSTUNNEL_MSA_LOG_OPTION, array());
        $log = is_array($log) ? $log : array();
        array_unshift($log, $entry + array('t' => time()));
        update_option(SMSTUNNEL_MSA_LOG_OPTION, array_slice($log, 0, SMSTUNNEL_MSA_LOG_SIZE), false);
    }

    public function clear_log() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'smstunnel-member-sms-alerts'));
        }
        check_admin_referer('smstunnel_msa_clear_log');
        delete_option(SMSTUNNEL_MSA_LOG_OPTION);
        wp_safe_redirect(admin_url('admin.php?page=smstunnel-member-sms-alerts'));
        exit;
    }

    private static function event_label($event) {
        $labels = array(
            'welcome'     => __('Registered', 'smstunnel-member-sms-alerts'),
            'pending'     => __('Waiting for approval', 'smstunnel-member-sms-alerts'),
            'approved'    => __('Account approved', 'smstunnel-member-sms-alerts'),
            'deactivated' => __('Deactivated', 'smstunnel-member-sms-alerts'),
            'membership'  => __('Membership set', 'smstunnel-member-sms-alerts'),
            'new_member'  => __('New member', 'smstunnel-member-sms-alerts'),
            'review'      => __('Needs your approval', 'smstunnel-member-sms-alerts'),
            'many'        => __('Several members at once', 'smstunnel-member-sms-alerts'),
        );
        return isset($labels[$event]) ? $labels[$event] : (string) $event;
    }

    private static function result_label($entry) {
        $x = isset($entry['x']) ? (string) $entry['x'] : '';
        switch (isset($entry['r']) ? $entry['r'] : '') {
            case 'sent':
                return __('Sent to SMSTunnel', 'smstunnel-member-sms-alerts');
            case 'failed':
                /* translators: %s: the reason SMSTunnel gave */
                return $x !== '' ? sprintf(__('Not sent: %s', 'smstunnel-member-sms-alerts'), $x) : __('Not sent: SMSTunnel did not accept it.', 'smstunnel-member-sms-alerts');
            case 'no_number':
                /* translators: %s: user meta key of the phone field */
                return sprintf(__('Not sent: no number in the member\'s "%s" field.', 'smstunnel-member-sms-alerts'), $x);
            case 'no_country_code':
                return __('Not sent: the number has no country code (it must start with + or 00).', 'smstunnel-member-sms-alerts');
            case 'not_textable':
                return __('Not sent: not a number that can be texted (not valid, or premium-rate).', 'smstunnel-member-sms-alerts');
            case 'no_core':
                return __('Not sent: the SMSTunnel plugin is not active.', 'smstunnel-member-sms-alerts');
            case 'not_linked':
                return __('Not sent: SMSTunnel is not linked to your phone yet.', 'smstunnel-member-sms-alerts');
            case 'not_active':
                return __('Not sent: the account was not active (it was waiting for approval, or already deactivated).', 'smstunnel-member-sms-alerts');
            case 'changed':
                return __('Not sent: the account changed again before the request ended.', 'smstunnel-member-sms-alerts');
            case 'too_many':
                /* translators: 1: number of members changed, 2: the most that get texts */
                return sprintf(__('Not sent: %1$s members changed in one go (several users selected on the Users screen, or an import); texts go only when at most %2$d change at once.', 'smstunnel-member-sms-alerts'), $x, SMSTUNNEL_MSA_MAX_MEMBERS);
            case 'number_used':
                return __('Not sent: this number got a text for another member in the last 24 hours.', 'smstunnel-member-sms-alerts');
            case 'hourly_limit':
                /* translators: %d: members texted per hour */
                return sprintf(__('Not sent: %d members were already texted after registrations in the last hour.', 'smstunnel-member-sms-alerts'), SMSTUNNEL_MSA_VISITOR_MEMBERS_PER_HOUR);
            case 'no_owner_number':
                return __('Not sent: none of your numbers can be texted.', 'smstunnel-member-sms-alerts');
            case 'empty':
                return __('Not sent: the message is empty.', 'smstunnel-member-sms-alerts');
        }
        return '';
    }

    // ─────────────────────────── Admin page ───────────────────────────

    public function add_menu_page() {
        add_submenu_page(
            'smstunnel',
            __('SMS for WP-Members', 'smstunnel-member-sms-alerts'),
            __('SMS for WP-Members', 'smstunnel-member-sms-alerts'),
            'manage_options',
            'smstunnel-member-sms-alerts',
            array($this, 'render_page')
        );
    }

    /**
     * Fields that can hold the member's number: the text, tel and number fields of WP-Members'
     * Fields tab (its "Phone" field, billing_phone, comes first).
     *
     * @return array Meta key => label.
     */
    private static function phone_fields() {
        $fields = array(
            'billing_phone' => __('Phone', 'smstunnel-member-sms-alerts'),
        );
        // WP-Members keeps its fields as rows of: order, label, meta key, type, …
        $rows = get_option('wpmembers_fields', array());
        $names = array('username', 'first_name', 'last_name', 'nickname', 'display_name', 'user_nicename');
        foreach (is_array($rows) ? $rows : array() as $row) {
            if (!is_array($row) || !isset($row[1], $row[2], $row[3]) || !is_string($row[2])) {
                continue;
            }
            $key = $row[2];
            if (!self::valid_field_key($key) || in_array($key, $names, true) || !in_array($row[3], array('text', 'tel', 'number'), true)) {
                continue;
            }
            $fields[$key] = is_string($row[1]) && $row[1] !== '' ? $row[1] : $key;
        }
        return $fields;
    }

    /**
     * Whether an event can happen with WP-Members' settings as they are, for the settings screen.
     *
     * @param string $event Event.
     * @return string Plain text, or '' when there is nothing to say.
     */
    private static function wpm_note($event) {
        if (!self::wpm_active()) {
            return '';
        }
        $moderated = self::wpm_setting('mod_reg');
        if (in_array($event, array('welcome', 'new_member'), true) && $moderated) {
            return __('Not used now: WP-Members\' "Moderate registration" setting is on, so new accounts wait for approval and the text below this one is used.', 'smstunnel-member-sms-alerts');
        }
        if (in_array($event, array('pending', 'review', 'approved', 'deactivated'), true) && !$moderated) {
            return __('Not used now: WP-Members\' "Moderate registration" setting is off.', 'smstunnel-member-sms-alerts');
        }
        if ('membership' === $event && !self::wpm_setting('enable_products')) {
            return __('Not used now: WP-Members\' "Enable memberships" setting is off.', 'smstunnel-member-sms-alerts');
        }
        return '';
    }

    public function render_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'smstunnel-member-sms-alerts'));
        }

        $s = self::get_settings();
        $o = SMSTUNNEL_MSA_OPTION;
        $fields = self::phone_fields();
        $other = !isset($fields[$s['phone_field']]);
        $member_titles = array(
            'welcome'     => __('Registered', 'smstunnel-member-sms-alerts'),
            'pending'     => __('Waiting for approval', 'smstunnel-member-sms-alerts'),
            'approved'    => __('Account approved', 'smstunnel-member-sms-alerts'),
            'deactivated' => __('Deactivated', 'smstunnel-member-sms-alerts'),
            'membership'  => __('Membership set', 'smstunnel-member-sms-alerts'),
        );
        $member_help = array(
            'welcome'     => __('When someone registers on the WP-Members registration form and can use the account at once.', 'smstunnel-member-sms-alerts'),
            'pending'     => __('When someone registers on the WP-Members registration form and the account waits for your approval.', 'smstunnel-member-sms-alerts'),
            'approved'    => __('When you activate the account, or activate it again after it was deactivated.', 'smstunnel-member-sms-alerts'),
            'deactivated' => __('When you deactivate an account that was active.', 'smstunnel-member-sms-alerts'),
            'membership'  => __('When a membership is given to the member or renewed (not at registration).', 'smstunnel-member-sms-alerts'),
        );
        $owner_titles = array(
            'new_member' => __('New member', 'smstunnel-member-sms-alerts'),
            'review'     => __('Needs your approval', 'smstunnel-member-sms-alerts'),
        );
        $owner_help = array(
            'new_member' => __('When someone registers on the WP-Members registration form and can use the account at once.', 'smstunnel-member-sms-alerts'),
            'review'     => __('When someone registers on the WP-Members registration form and waits for your approval.', 'smstunnel-member-sms-alerts'),
        );
        $log = get_option(SMSTUNNEL_MSA_LOG_OPTION, array());
        $log = is_array($log) ? $log : array();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('SMSTunnel Member SMS Alerts', 'smstunnel-member-sms-alerts'); ?></h1>

            <?php
            // This page is not under Settings, so WordPress does not show the messages from saving by itself.
            settings_errors();
            ?>

            <?php echo wp_kses_post(self::app_note()); ?>

            <?php if (self::core_active() && !self::core_linked()) : ?>
                <div class="notice notice-warning inline"><p>
                    <?php esc_html_e('SMSTunnel is not linked to your phone yet, so no text is sent.', 'smstunnel-member-sms-alerts'); ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=smstunnel-quick-setup')); ?>"><?php esc_html_e('Link your phone', 'smstunnel-member-sms-alerts'); ?></a>
                </p></div>
            <?php endif; ?>

            <p><?php esc_html_e('This add-on works with the WP-Members plugin. Each text goes to one member, about their own account, or to your own numbers. Each one is off until you turn it on.', 'smstunnel-member-sms-alerts'); ?></p>

            <form method="post" action="options.php">
                <?php settings_fields('smstunnel_msa_group'); ?>

                <h2><?php esc_html_e('Member\'s number', 'smstunnel-member-sms-alerts'); ?></h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th><label for="smstunnel-msa-phone-field"><?php esc_html_e('Phone field', 'smstunnel-member-sms-alerts'); ?></label></th>
                        <td>
                            <select id="smstunnel-msa-phone-field" name="<?php echo esc_attr($o); ?>[phone_field]">
                                <?php foreach ($fields as $key => $label) : ?>
                                    <option value="<?php echo esc_attr($key); ?>" <?php selected($s['phone_field'], $key); ?>><?php echo esc_html(self::plain($label) . ' (' . $key . ')'); ?></option>
                                <?php endforeach; ?>
                                <option value="__other" <?php selected($other); ?>><?php esc_html_e('Another field key:', 'smstunnel-member-sms-alerts'); ?></option>
                            </select>
                            <input type="text" class="regular-text code" name="<?php echo esc_attr($o); ?>[phone_field_other]" value="<?php echo esc_attr($other ? $s['phone_field'] : ''); ?>" aria-label="<?php esc_attr_e('Another field key', 'smstunnel-member-sms-alerts'); ?>" placeholder="mobile">
                            <p class="description"><?php esc_html_e('The WP-Members field (its meta key) where members type their mobile number. Only numbers written with the country code, starting with + or 00 (for example +40712345678), get a text; ask for that format in the field\'s label. Members without a number that can be texted are skipped and listed below.', 'smstunnel-member-sms-alerts'); ?></p>
                        </td>
                    </tr>
                </table>

                <h2><?php esc_html_e('Texts to the member', 'smstunnel-member-sms-alerts'); ?></h2>
                <p><?php esc_html_e('Placeholders:', 'smstunnel-member-sms-alerts'); ?>
                    <code>{first_name}</code> <code>{display_name}</code> <code>{username}</code>
                    <code>{site_name}</code> <code>{login_url}</code> <code>{profile_url}</code>
                    <code>{membership}</code> <code>{valid_until}</code>
                </p>
                <table class="form-table" role="presentation">
                    <?php foreach (self::member_events() as $event) : ?>
                        <tr>
                            <th><?php echo esc_html($member_titles[$event]); ?></th>
                            <td>
                                <label><input type="checkbox" name="<?php echo esc_attr($o . '[' . $event . '_on]'); ?>" value="yes" <?php checked($s[$event . '_on'], 'yes'); ?>>
                                <?php echo esc_html($member_help[$event]); ?></label>
                                <textarea name="<?php echo esc_attr($o . '[' . $event . '_text]'); ?>" rows="2" class="large-text" aria-label="<?php echo esc_attr($member_titles[$event]); ?>"><?php echo esc_textarea(self::plain($s[$event . '_text'])); ?></textarea>
                                <?php $note = self::wpm_note($event); ?>
                                <?php if ($note !== '') : ?>
                                    <p class="description"><?php echo esc_html($note); ?></p>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>

                <h2><?php esc_html_e('Texts to you', 'smstunnel-member-sms-alerts'); ?></h2>
                <p><?php esc_html_e('Placeholders:', 'smstunnel-member-sms-alerts'); ?>
                    <code>{display_name}</code> <code>{username}</code> <code>{email}</code>
                    <code>{site_name}</code> <code>{edit_url}</code> <code>{review_url}</code>
                </p>
                <table class="form-table" role="presentation">
                    <tr>
                        <th><label for="smstunnel-msa-owner-numbers"><?php esc_html_e('Your numbers', 'smstunnel-member-sms-alerts'); ?></label></th>
                        <td>
                            <textarea id="smstunnel-msa-owner-numbers" name="<?php echo esc_attr($o); ?>[owner_numbers]" rows="3" class="regular-text" placeholder="+40712345678"><?php echo esc_textarea($s['owner_numbers']); ?></textarea>
                            <p class="description"><?php esc_html_e('Up to 3 numbers, one per line, with the country code.', 'smstunnel-member-sms-alerts'); ?></p>
                        </td>
                    </tr>
                    <?php foreach (self::owner_events() as $event) : ?>
                        <tr>
                            <th><?php echo esc_html($owner_titles[$event]); ?></th>
                            <td>
                                <label><input type="checkbox" name="<?php echo esc_attr($o . '[' . $event . '_on]'); ?>" value="yes" <?php checked($s[$event . '_on'], 'yes'); ?>>
                                <?php echo esc_html($owner_help[$event]); ?></label>
                                <textarea name="<?php echo esc_attr($o . '[' . $event . '_text]'); ?>" rows="2" class="large-text" aria-label="<?php echo esc_attr($owner_titles[$event]); ?>"><?php echo esc_textarea(self::plain($s[$event . '_text'])); ?></textarea>
                                <?php $note = self::wpm_note($event); ?>
                                <?php if ($note !== '') : ?>
                                    <p class="description"><?php echo esc_html($note); ?></p>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>

                <?php submit_button(); ?>
            </form>

            <h2><?php esc_html_e('Last texts', 'smstunnel-member-sms-alerts'); ?></h2>
            <p class="description"><?php
                /* translators: %d: number of entries kept */
                printf(esc_html__('The last %d texts this add-on handled, sent or not. The words of the texts are not kept.', 'smstunnel-member-sms-alerts'), (int) SMSTUNNEL_MSA_LOG_SIZE);
            ?></p>
            <?php if (!$log) : ?>
                <p><?php esc_html_e('None yet.', 'smstunnel-member-sms-alerts'); ?></p>
            <?php else : ?>
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('When', 'smstunnel-member-sms-alerts'); ?></th>
                            <th><?php esc_html_e('Text', 'smstunnel-member-sms-alerts'); ?></th>
                            <th><?php esc_html_e('Member', 'smstunnel-member-sms-alerts'); ?></th>
                            <th><?php esc_html_e('To', 'smstunnel-member-sms-alerts'); ?></th>
                            <th><?php esc_html_e('Result', 'smstunnel-member-sms-alerts'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($log as $entry) : ?>
                            <?php
                            if (!is_array($entry)) {
                                continue;
                            }
                            $member = '';
                            if (!empty($entry['u'])) {
                                $user = get_userdata((int) $entry['u']);
                                $member = '#' . (int) $entry['u'] . ' ' . ($user ? $user->user_login : __('(deleted)', 'smstunnel-member-sms-alerts'));
                            }
                            $to = '';
                            if (isset($entry['to'])) {
                                $to = 'owner' === $entry['to'] ? __('You', 'smstunnel-member-sms-alerts') : __('Member', 'smstunnel-member-sms-alerts');
                                if (!empty($entry['n'])) {
                                    $to .= ' ' . $entry['n'];
                                }
                            }
                            ?>
                            <tr>
                                <td><?php echo esc_html(isset($entry['t']) ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $entry['t']) : ''); ?></td>
                                <td><?php echo esc_html(self::event_label(isset($entry['e']) ? $entry['e'] : '')); ?></td>
                                <td><?php echo esc_html($member); ?></td>
                                <td><?php echo esc_html($to); ?></td>
                                <td><?php echo esc_html(self::result_label($entry)); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="smstunnel_msa_clear_log">
                    <?php wp_nonce_field('smstunnel_msa_clear_log'); ?>
                    <?php submit_button(__('Clear the list', 'smstunnel-member-sms-alerts'), 'secondary', 'smstunnel-msa-clear', false); ?>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }
}

add_action('plugins_loaded', array('SMSTunnel_Member_SMS_Alerts', 'get_instance'));
