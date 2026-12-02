<?php

namespace Ezoic_Namespace;

// Otherwise only loaded with the admin settings, after the migration has run.
require_once __DIR__ . '/class-ezoic-integration-cache-integrator.php';

/**
 * One-time move of installs on the legacy WordPress proxy integration to the
 * plugin's JavaScript integration.
 *
 * Runs on plugin load. The marker option is the idempotency guard: once it
 * exists the migration never runs again, and other components read it to
 * retire proxy-only behavior.
 */
class Ezoic_Integration_WP_To_JS_Migration
{
	const MARKER_OPTION      = 'ezoic_wp_proxy_migrated';
	const PLACEHOLDER_EVENT  = 'ezoic_wp_to_js_initialize_placeholders';
	const CLOUD_SUFFIX       = '|cloud';
	const LOCK_OPTION        = 'ezoic_wp_proxy_migrating';
	const LOCK_TTL           = 300;
	const CLOUD_SEEN_OPTION  = 'ezoic_wp_proxy_cloud_seen';
	const CLOUD_SEEN_REFRESH = 86400;
	const CLOUD_SEEN_BLOCKS  = 604800;

	const EZOIC_CACHE_CONFIG_LINE = "define( 'EZOIC_CACHE', true ); // Added by the Ezoic Integration.";
	// Written directly above EZOIC_CACHE by Ezoic_Integration_Cache_Integrator::configure_wp_config().
	const PAIRED_WP_CACHE_CONFIG_LINE = "define( 'WP_CACHE', true );";

	/**
	 * Whether this install was moved off the WordPress proxy.
	 *
	 * @return bool
	 */
	public static function is_migrated()
	{
		if (!function_exists('get_option')) {
			return false;
		}

		return \get_option(self::MARKER_OPTION, false) !== false;
	}

	/**
	 * Whether the WordPress proxy is still on (explicitly enabled, not migrated).
	 *
	 * @return bool
	 */
	public static function is_wp_proxy_enabled()
	{
		if (!function_exists('get_option') || self::is_migrated()) {
			return false;
		}

		$options = \get_option('ezoic_integration_options');
		if (!is_array($options) || !array_key_exists('disable_wp_integration', $options)) {
			return false;
		}

		$flag = $options['disable_wp_integration'];

		return $flag === 0 || $flag === '0' || $flag === false;
	}

	/**
	 * Whether the current request carries the cloud header. Any visitor can send
	 * it, so only trust it together with is_cloud_install().
	 *
	 * @return bool
	 */
	public static function is_cloud_request()
	{
		return isset($_SERVER['HTTP_X_MIDDLETON']) && (string) $_SERVER['HTTP_X_MIDDLETON'] === '1';
	}

	/**
	 * Whether the stored integration check found this site on cloud integration.
	 *
	 * @return bool
	 */
	public static function is_cloud_install()
	{
		if (!function_exists('get_option')) {
			return false;
		}

		$status = \get_option('ezoic_integration_status');

		return is_array($status) && isset($status['integration_type']) && $status['integration_type'] === 'cloud';
	}

	/**
	 * Migrate a proxy-on install once. Returns true when the migration ran.
	 *
	 * A failure before the proxy is off leaves no marker, so the next request
	 * retries; every step is safe to repeat.
	 *
	 * @return bool
	 */
	public static function maybe_run()
	{
		$required = array('get_option', 'add_option', 'update_option', 'delete_option', 'set_transient', 'delete_transient');
		foreach ($required as $function) {
			if (!function_exists($function)) {
				return false;
			}
		}

		if (!self::is_wp_proxy_enabled()) {
			return false;
		}

		// The stored check goes stale and the header is visitor-controlled; act only
		// when both agree, otherwise leave the proxy on for a later request.
		$is_cloud      = self::is_cloud_install();
		$cloud_request = self::is_cloud_request();
		if ($cloud_request && !$is_cloud) {
			self::record_cloud_seen();
			return false;
		}
		if ($is_cloud !== $cloud_request) {
			return false;
		}
		// A recent cloud sighting means a header-less request may be a loopback or
		// direct hit on a cloud site; JS there would add a second ad stack.
		if (!$is_cloud && self::cloud_seen_within(self::CLOUD_SEEN_BLOCKS)) {
			return false;
		}

		if (!self::acquire_lock()) {
			return false;
		}

		$version = defined('EZOIC_INTEGRATION_VERSION') ? EZOIC_INTEGRATION_VERSION : '0';

		try {
			// JS before proxy-off: a failure in between leaves both on, never neither.
			if (!$is_cloud) {
				self::enable_js_integration();
			}

			$options = \get_option('ezoic_integration_options');
			$options['disable_wp_integration'] = 1;
			// Left on, the next settings save would remove whatever cache drop-in exists by then.
			if (array_key_exists('caching', $options)) {
				$options['caching'] = 0;
			}
			\update_option('ezoic_integration_options', $options);

			if (!self::required_steps_done($is_cloud)) {
				throw new \RuntimeException('required option writes did not persist');
			}

			\add_option(self::MARKER_OPTION, $is_cloud ? $version . self::CLOUD_SUFFIX : $version);
		} catch (\Throwable $e) {
			self::release_lock();
			error_log('Ezoic WP to JS migration failed, will retry: ' . $e->getMessage());
			return false;
		}

		self::release_lock();
		\delete_option(self::CLOUD_SEEN_OPTION);

		try {
			self::run_follow_up_steps($is_cloud);
		} catch (\Throwable $e) {
			error_log('Ezoic WP to JS migration follow-up: ' . $e->getMessage());
		}

		return true;
	}

	/**
	 * Take the migration lock. A lock older than LOCK_TTL belongs to a request
	 * that died mid-run and is taken over. add_option's existence check narrows
	 * the race but is not atomic on every database; the steps are idempotent.
	 *
	 * @return bool
	 */
	private static function acquire_lock()
	{
		$now = time();
		if (\add_option(self::LOCK_OPTION, $now, '', 'no')) {
			return true;
		}

		$held_since = (int) \get_option(self::LOCK_OPTION, 0);
		if ($held_since > 0 && $now - $held_since < self::LOCK_TTL) {
			return false;
		}

		\delete_option(self::LOCK_OPTION);

		return (bool) \add_option(self::LOCK_OPTION, $now, '', 'no');
	}

	private static function release_lock()
	{
		\delete_option(self::LOCK_OPTION);
	}

	/**
	 * Note a cloud-routed request on a site whose stored status is not cloud.
	 * Rewritten at most once a day so busy sites do not write per request.
	 */
	private static function record_cloud_seen()
	{
		if (!self::cloud_seen_within(self::CLOUD_SEEN_REFRESH)) {
			\update_option(self::CLOUD_SEEN_OPTION, time(), 'no');
		}
	}

	/**
	 * @param int $seconds
	 * @return bool
	 */
	private static function cloud_seen_within($seconds)
	{
		$seen = (int) \get_option(self::CLOUD_SEEN_OPTION, 0);

		return $seen > 0 && time() - $seen < $seconds;
	}

	/**
	 * Turn JavaScript integration on and seed default suboptions where unset.
	 */
	private static function enable_js_integration()
	{
		\update_option('ezoic_js_integration_enabled', true);

		$js_options = \get_option('ezoic_js_integration_options');
		if (!is_array($js_options)) {
			$js_options = array();
		}
		$js_settings = new Ezoic_JS_Integration_Settings();
		foreach ($js_settings->default_js_integration_options() as $key => $value) {
			if (!array_key_exists($key, $js_options)) {
				$js_options[$key] = $value;
			}
		}
		\update_option('ezoic_js_integration_options', $js_options);
	}

	/**
	 * Read back the writes the marker depends on (update_option returns false
	 * both on failure and on an unchanged value, so its result proves nothing).
	 *
	 * @param bool $is_cloud
	 * @return bool
	 */
	private static function required_steps_done($is_cloud)
	{
		$options = \get_option('ezoic_integration_options');
		if (!is_array($options) || !isset($options['disable_wp_integration']) || (int) $options['disable_wp_integration'] !== 1) {
			return false;
		}

		if ($is_cloud) {
			return true;
		}

		if (!\get_option('ezoic_js_integration_enabled', false)) {
			return false;
		}

		$js_options  = \get_option('ezoic_js_integration_options');
		$js_settings = new Ezoic_JS_Integration_Settings();

		return is_array($js_options)
			&& array_diff_key($js_settings->default_js_integration_options(), $js_options) === array();
	}

	/**
	 * Best-effort steps after the switch; a failure here never blocks the marker.
	 *
	 * @param bool $is_cloud
	 */
	private static function run_follow_up_steps($is_cloud)
	{
		self::retire_ezoic_cache_dropin_on_site();

		if ($is_cloud) {
			return;
		}

		\delete_transient('ezoic_duplicate_scripts_check');

		$status = \get_option('ezoic_integration_status');
		if (is_array($status)) {
			$status['check_time'] = '';
			\update_option('ezoic_integration_status', $status);
		}

		Ezoic_Integration_Plugin_Data_Service::schedule_plugin_data_send();

		\set_transient('ezoic_clear_caches', true);
		// Page-cache plugins load after this one, so purge once their functions exist.
		if (function_exists('add_action')) {
			\add_action('init', array(__CLASS__, 'purge_page_caches'), 20);
		}

		if (function_exists('wp_schedule_single_event') && function_exists('wp_next_scheduled') && !\wp_next_scheduled(self::PLACEHOLDER_EVENT)) {
			\wp_schedule_single_event(time(), self::PLACEHOLDER_EVENT);
		}
	}

	/**
	 * Purge W3TC / WP Super Cache / WP Rocket through the admin purge path.
	 */
	public static function purge_page_caches()
	{
		if (!class_exists(__NAMESPACE__ . '\\Ezoic_Integration_Admin')) {
			return;
		}

		$version = defined('EZOIC_INTEGRATION_VERSION') ? EZOIC_INTEGRATION_VERSION : '0';
		$admin   = new Ezoic_Integration_Admin(EZOIC__PLUGIN_SLUG, $version);
		$admin->clear_plugin_caches();
	}

	/**
	 * Cron callback: create default placeholders when the install has none.
	 */
	public static function initialize_placeholders()
	{
		if (!self::is_migrated() || !class_exists(__NAMESPACE__ . '\\Ezoic_AdTester')) {
			return;
		}

		try {
			$adtester = new Ezoic_AdTester();
			if (!empty($adtester->config->placeholders)) {
				return;
			}

			$adtester->force_generate_placeholders();
			$adtester->initialize_config();
		} catch (\Throwable $e) {
			error_log('Ezoic WP to JS migration placeholders: ' . $e->getMessage());
		}
	}

	/**
	 * Retire the Ezoic page cache on this site: drop-in, wp-config flag, cached
	 * proxied pages and the cache-dir rewrite.
	 */
	private static function retire_ezoic_cache_dropin_on_site()
	{
		if (!defined('WP_CONTENT_DIR') || !defined('ABSPATH')) {
			return;
		}

		try {
			$integrator = new Ezoic_Integration_Cache_Integrator();
			$slug       = defined('EZOIC__PLUGIN_SLUG') ? EZOIC__PLUGIN_SLUG : 'ezoic-integration';
			self::retire_ezoic_cache_dropin($integrator->advanced_cache_path, $integrator->config_path, $slug);

			$w3tc_dropin = WP_CONTENT_DIR . '/plugins/w3-total-cache/wp-content/advanced-cache.php';
			self::strip_dropin_block($w3tc_dropin);

			$identifier = new Ezoic_Integration_Cache_Identifier();
			$identifier->remove_htaccess_file();

			if (isset($_SERVER['REQUEST_URI'])) {
				$cache = new Ezoic_Integration_Cache();
				$cache->clear();
			}
		} catch (\Throwable $e) {
			// Cleanup is best effort; a failure here must never break page load.
			error_log('Ezoic WP to JS migration cache cleanup: ' . $e->getMessage());
		}
	}

	/**
	 * Strip the Ezoic handler block from advanced-cache.php, delete the file
	 * only when Ezoic generated all of it, and drop the EZOIC_CACHE line from
	 * wp-config. WP_CACHE goes only when this call deleted the Ezoic drop-in
	 * and it is the line Ezoic wrote directly above EZOIC_CACHE: another cache
	 * plugin may rely on it otherwise.
	 *
	 * @param string $dropin_path Path to advanced-cache.php.
	 * @param string $config_path Path to wp-config.php ('' when unknown).
	 * @param string $plugin_slug Plugin directory name used in the generated drop-in.
	 */
	public static function retire_ezoic_cache_dropin($dropin_path, $config_path, $plugin_slug)
	{
		$dropin_deleted = false;
		if (is_file($dropin_path) && is_writable($dropin_path)) {
			$content = file_get_contents($dropin_path);
			if ($content !== false) {
				$stripped  = Ezoic_Integration_Cache_Identifier::strip_php_cache_handler_block($content);
				$remainder = $stripped === null ? $content : $stripped;

				if (self::is_ezoic_owned_dropin($remainder, $plugin_slug)) {
					$dropin_deleted = unlink($dropin_path) && !file_exists($dropin_path);
				} elseif ($stripped !== null) {
					self::replace_file($dropin_path, $stripped, true);
				}
			}
		}

		if ($config_path !== '' && is_file($config_path) && is_writable($config_path)) {
			$config = file_get_contents($config_path);
			if ($config !== false) {
				$updated = self::remove_ezoic_config_lines($config, $dropin_deleted);
				if ($updated !== $config) {
					self::replace_file($config_path, $updated);
				}
			}
		}
	}

	/**
	 * Remove the Ezoic EZOIC_CACHE line(s), and the paired WP_CACHE line above
	 * each when asked, keeping every other byte (line endings included).
	 *
	 * @param string $config wp-config.php contents.
	 * @param bool   $remove_paired_wp_cache
	 * @return string
	 */
	private static function remove_ezoic_config_lines($config, $remove_paired_wp_cache)
	{
		// Alternating line text and its terminator ('' after the last line).
		$parts = preg_split("/(\r\n|\n|\r)/", $config, -1, PREG_SPLIT_DELIM_CAPTURE);
		if ($parts === false) {
			return $config;
		}

		$lines = array();
		for ($i = 0, $n = count($parts); $i < $n; $i += 2) {
			$lines[] = array($parts[$i], isset($parts[$i + 1]) ? $parts[$i + 1] : '');
		}

		$drop = array();
		foreach ($lines as $index => $line) {
			if (trim($line[0]) !== self::EZOIC_CACHE_CONFIG_LINE) {
				continue;
			}
			$drop[$index] = true;
			if ($remove_paired_wp_cache && $index > 0 && $lines[$index - 1][0] === self::PAIRED_WP_CACHE_CONFIG_LINE) {
				$drop[$index - 1] = true;
			}
		}

		$out = '';
		foreach ($lines as $index => $line) {
			if (!isset($drop[$index])) {
				$out .= $line[0] . $line[1];
			}
		}

		return $out;
	}

	/**
	 * Replace a file through a temp file in the same directory and rename(),
	 * so a concurrent include never reads a partial file. The temp file is
	 * always removed. When the swap is not possible (temp not creatable, owner
	 * or group would change, rename fails) the original is left untouched, or
	 * written in place when $in_place_fallback is set.
	 *
	 * @param string $path
	 * @param string $contents
	 * @param bool   $in_place_fallback For content that must not survive (the Ezoic handler block).
	 * @return bool
	 */
	private static function replace_file($path, $contents, $in_place_fallback = false)
	{
		if (self::swap_in_file($path, $contents)) {
			return true;
		}

		return $in_place_fallback && file_put_contents($path, $contents) === strlen($contents);
	}

	/**
	 * @param string $path
	 * @param string $contents
	 * @return bool
	 */
	private static function swap_in_file($path, $contents)
	{
		$perms = fileperms($path);
		$owner = fileowner($path);
		$group = filegroup($path);
		if ($perms === false || $owner === false || $group === false) {
			return false;
		}

		$temp   = dirname($path) . '/.' . basename($path) . '.ezoic-' . uniqid('', true) . '.tmp';
		$handle = @fopen($temp, 'xb');
		if ($handle === false) {
			return false;
		}

		$written = fwrite($handle, $contents);
		$closed  = fclose($handle);
		$swapped = $written === strlen($contents)
			&& $closed
			&& fileowner($temp) === $owner
			&& filegroup($temp) === $group
			&& @chmod($temp, $perms & 07777)
			&& @rename($temp, $path);
		if (!$swapped) {
			@unlink($temp);
		}

		return $swapped;
	}

	/**
	 * @param string $content Drop-in content after the Ezoic block strip.
	 * @param string $plugin_slug Plugin directory name.
	 * @return bool
	 */
	private static function is_ezoic_owned_dropin($content, $plugin_slug)
	{
		$normalized = trim(str_replace(array("\r\n", "\r"), "\n", $content));
		if ($normalized === '' || $normalized === '<?php') {
			return true;
		}

		return $normalized === trim(Ezoic_Integration_Cache_Integrator::advanced_cache_contents($plugin_slug));
	}

	/**
	 * @param string $path advanced-cache.php owned by another plugin.
	 */
	private static function strip_dropin_block($path)
	{
		if (!is_file($path) || !is_writable($path)) {
			return;
		}

		$content = file_get_contents($path);
		if ($content === false) {
			return;
		}

		$stripped = Ezoic_Integration_Cache_Identifier::strip_php_cache_handler_block($content);
		if ($stripped !== null) {
			self::replace_file($path, $stripped, true);
		}
	}
}
