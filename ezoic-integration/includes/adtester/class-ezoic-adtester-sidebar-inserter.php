<?php

namespace Ezoic_Namespace;

class Ezoic_AdTester_Sidebar_Inserter extends Ezoic_AdTester_Inserter
{
	private $has_run = false;
	private static $suppressed = false;

	public function __construct($config)
	{
		parent::__construct($config);
	}

	/**
	 * Insert sidebar placeholders
	 */
	public function insert()
	{
		if ($this->has_run) {
			Ezoic_Integration_Logger::console_debug(
				"Sidebar inserter skipped - already run",
				'Sidebar Ads'
			);
			return;
		}

		$sidebars = get_option('sidebars_widgets');

		if (empty($sidebars)) {
			Ezoic_Integration_Logger::console_debug("Sidebar inserter exit: sidebars empty", 'Sidebar Ads');
			return;
		}

		// Attempt to find the correct sidebar, based on configurable id
		if (!array_key_exists($this->config->sidebar_id, $sidebars) || !is_array($sidebars[$this->config->sidebar_id]) || count($sidebars[$this->config->sidebar_id]) === 0) {
			Ezoic_Integration_Logger::console_debug("Sidebar inserter exit: sidebar '{$this->config->sidebar_id}' not found or empty", 'Sidebar Ads', 'warn');
			return;
		}

		// No widgets in this sidebar
		if (count($sidebars[$this->config->sidebar_id]) === 0) {
			Ezoic_Integration_Logger::console_debug("Sidebar inserter exit: no widgets in sidebar", 'Sidebar Ads');
			return;
		}

		// If the custom sidebar widget was not defined, do not attempt to add
		if (!class_exists('Ezoic_Namespace\Ezoic_AdTester_Widget')) {
			return;
		}

		// Get insertion rules
		$insertion_rules = $this->get_rules();
		if (count($insertion_rules) === 0) {
			// No rules found, return
			return;
		}

		// Register widget, if needed
		if (is_active_widget(false, false, 'ezoic_adtester_widget', true) === false) {
			Ezoic_Integration_Logger::console_debug(
				"Registering AdTester widget class",
				'Sidebar Ads',
				'info'
			);
			register_widget('Ezoic_Namespace\Ezoic_AdTester_Widget');
		} else {
			Ezoic_Integration_Logger::console_debug(
				"AdTester widget already registered",
				'Sidebar Ads',
				'info'
			);
		}

		$sidebar_id = $this->config->sidebar_id;
		$layout = self::build_position_layout($sidebars[$sidebar_id], $this->config);

		foreach ($insertion_rules as $rule_idx => $rule) {
			if ($rule_idx >= $layout['widget_count'] && !self::renders_after_last_widget($rule->position_type)) {
				Ezoic_Integration_Logger::console_debug(
					"Sidebar placement skipped - wanted position {$rule_idx} but only {$layout['widget_count']} widgets exist. Position type {$rule->position_type} not allowed at end.",
					'Sidebar Ads',
					'warn',
					$rule->position_id
				);
			}
		}

		self::save_layout($sidebars, $sidebar_id, $layout);

		$this->has_run = true;
	}

	/**
	 * Stored sidebar layout shared by Ezoic_AdPos (widgets_init) and this inserter (wp).
	 *
	 * It must not depend on the request: both writers produce it, and a per-page layout
	 * rewrites sidebars_widgets on every view, which page-cache plugins treat as a purge.
	 * A marker precedes every real widget and each marker resolves the current page's rule
	 * for its slot when rendered. Instance numbers must exist when WordPress registers
	 * widgets (widgets_init:100), so every slot any page type may use is in the layout.
	 *
	 * @param array $widgets Widget ids of the configured sidebar.
	 * @param Ezoic_AdTester_Config $config AdTester configuration.
	 * @return array widgets (new sidebar list), options (widget_ezoic_adpos_widget), widget_count.
	 */
	public static function build_position_layout($widgets, $config)
	{
		$new_widgets = array();
		$options = array();
		$number = 1;
		$widget_count = 0;

		foreach ($widgets as $widget) {
			if (\ez_stripos($widget, 'ezoic_') === 0) {
				continue;
			}

			$new_widgets[] = 'ezoic_adpos_widget-' . $number;
			$options[$number] = array('position' => $widget_count);
			$number++;

			$new_widgets[] = $widget;
			$widget_count++;
		}

		foreach (self::get_after_last_positions($config, $widget_count) as $position) {
			$new_widgets[] = 'ezoic_adpos_widget-' . $number;
			$options[$number] = array('position' => $position, 'after_last' => true);
			$number++;
		}

		return array(
			'widgets' => $new_widgets,
			'options' => $options,
			'widget_count' => $widget_count,
		);
	}

	/**
	 * Write a layout from build_position_layout(), skipping options that already hold it.
	 */
	public static function save_layout($sidebars, $sidebar_id, $layout)
	{
		$sidebars[$sidebar_id] = $layout['widgets'];

		if (get_option('widget_ezoic_adpos_widget') !== $layout['options']) {
			update_option('widget_ezoic_adpos_widget', $layout['options']);
		}
		if (get_option('sidebars_widgets') !== $sidebars) {
			update_option('sidebars_widgets', $sidebars);
		}
	}

	/**
	 * Whether a rule slotted at or past the last widget is shown at the end of the sidebar.
	 */
	public static function renders_after_last_widget($position_type)
	{
		return $position_type === 'sidebar_bottom' || strpos((string) $position_type, 'sidebar_floating') !== false;
	}

	/**
	 * Mark this request as one where AdTester skips insertion (excluded URL, ads disabled, ...).
	 * The stored layout outlives the request, so its markers must not render on such pages.
	 */
	public static function suppress_for_request()
	{
		self::$suppressed = true;
	}

	public static function is_suppressed()
	{
		return self::$suppressed;
	}

	/**
	 * Sidebar slots at or past $widget_count that any page type's eligible rule uses.
	 */
	private static function get_after_last_positions($config, $widget_count)
	{
		$positions = array();
		if (empty($config->placeholder_config) || !is_array($config->placeholder_config)) {
			return $positions;
		}

		foreach ($config->placeholder_config as $ph_config) {
			if ($ph_config->display != 'after_widget') {
				continue;
			}

			$position = (int) $ph_config->display_option;
			if ($position < $widget_count || isset($positions[$position])) {
				continue;
			}

			if (!isset($config->placeholders[$ph_config->placeholder_id])) {
				continue;
			}

			$placeholder = $config->placeholders[$ph_config->placeholder_id];
			if (self::should_replace_sidebar_placeholder($placeholder->position_type)) {
				continue;
			}

			if (!Ezoic_AdTester_Inserter::should_include_placeholder($config, $placeholder)) {
				continue;
			}

			$positions[$position] = $position;
		}

		\ksort($positions, SORT_NUMERIC);

		return array_values($positions);
	}

	/**
	 * Whether legacy sidebar placeholders should be suppressed for scroll rail replacement.
	 *
	 * @param string $position_type Placeholder position type.
	 * @return bool
	 */
	public static function should_replace_sidebar_placeholder($position_type)
	{
		if (!get_option('ezoic_js_integration_enabled', false)) {
			return false;
		}

		$options = get_option('ezoic_js_integration_options', array());
		if (empty($options['js_use_wp_placeholders'])) {
			return false;
		}

		if (empty($options['js_auto_insert_scripts'])) {
			return false;
		}

		if (empty($options['js_enable_scroll_rails'])) {
			return false;
		}

		if (empty($options['js_scroll_rail_replace_sidebar'])) {
			return false;
		}

		if (!class_exists(__NAMESPACE__ . '\\Ezoic_JS_Integration_Settings')) {
			return false;
		}

		$selector_raw = isset($options['js_scroll_rail_selectors']) ? $options['js_scroll_rail_selectors'] : '';
		$selectors = Ezoic_JS_Integration_Settings::parse_scroll_rail_selectors($selector_raw);
		if (empty($selectors)) {
			return false;
		}

		if ($position_type === 'sidebar_bottom' || strpos((string) $position_type, 'sidebar_floating') === 0) {
			return true;
		}

		return false;
	}

	/**
	 * Returns a map of relavent rules
	 */
	private function get_rules()
	{
		$rules = array();
		$added_placements = array(); // Track which placements we've already added

		foreach ($this->config->placeholder_config as $ph_config) {
			if (
				$ph_config->page_type == $this->page_type &&	// Current page type
				$ph_config->display != 'disabled' &&			// Rule is enabled
				$ph_config->display == 'after_widget'			// Rule is a sidebar rule
			) {
				if (!isset($this->config->placeholders[$ph_config->placeholder_id])) {
					Ezoic_Integration_Logger::console_debug(
						"Rule skipped - placeholder_id '{$ph_config->placeholder_id}' not found in config.",
						'Sidebar Ads',
						'warn'
					);
					continue;
				}
				$placeholder = $this->config->placeholders[$ph_config->placeholder_id];

				// Skip if we've already added this placement ID
				if (in_array($placeholder->position_id, $added_placements)) {
					continue;
				}

				if (self::should_replace_sidebar_placeholder($placeholder->position_type)) {
					Ezoic_Integration_Logger::console_debug(
						"Sidebar rule rejected for scroll rail replacement: Placement {$placeholder->position_id} for position type {$placeholder->position_type}",
						'Sidebar Ads',
						'info',
						$placeholder->position_id
					);
					continue;
				}

				if (Ezoic_AdTester_Inserter::should_include_placeholder($this->config, $placeholder)) {
					$rules[(int) $ph_config->display_option] = $placeholder;
					$added_placements[] = $placeholder->position_id;
				} else {
					Ezoic_Integration_Logger::console_debug(
						"Sidebar rule rejected: Placement {$placeholder->position_id} for position type {$placeholder->position_type}",
						'Sidebar Ads',
						'info',
						$placeholder->position_id
					);
				}
			}
		}

		\ksort($rules, SORT_NUMERIC);

		return $rules;
	}
}
