/**
 * Visibility → Conditional Logic field list sync.
 *
 * GravityKit Advanced Filtering registers `gravityview_adv_filter_admin` (assets/js/advanced-filter.js)
 * with only jQuery as a dependency. On many sites it runs before/in a different order than the Query
 * Filters bundle, captures `let { fields: a } = window.gkQueryFilters_advanced_filters` once, and may
 * overwrite that closure via `a.length || r()` (an AJAX call that does NOT include Multiple Forms
 * joined-form rows). The page-level `gkQueryFilters_advanced_filters.fields` still contains the merged
 * list our PHP filter built — but the per-field Visibility dialog uses the stale closure variable.
 *
 * This script runs after `advanced-filter.js`, listens for the Visibility dialog opening on a
 * GravityView field, and pushes the up-to-date `window.gkQueryFilters_advanced_filters.fields` into
 * that Query Filters instance via its public `updateFields` API.
 *
 * Also normalizes `forms[].id` to integers — the form selector compares with `parseInt`/strict
 * equality, so a string id will exclude rows whose `form_id` is numeric.
 *
 * @package gv-adv-filters-fields-on-multiple-forms
 */
(function ($) {
	'use strict';

	function syncDialog(ev) {
		var $logic = $(ev.target).find('.gv-setting-container-conditional_logic_container .gv-field-conditional-logic');

		// jQuery UI moves the dialog to <body>, so the delegated `.gv-fields` target may no longer
		// contain the conditional logic widget. Wait one tick, then fall back to the visible dialog.
		window.setTimeout(function () {
			var data = window.gkQueryFilters_advanced_filters;
			if (!data || !Array.isArray(data.fields)) {
				return;
			}
			if (!$logic.length) {
				$logic = $('.ui-dialog:visible .gv-field-conditional-logic').first();
			}
			if (!$logic.length) {
				return;
			}
			if (Array.isArray(data.forms)) {
				data.forms = data.forms.map(function (f) {
					return { id: parseInt(f.id, 10), title: f.title || '' };
				});
			}
			var api = $logic.data('query-filters');
			if (api && typeof api.updateFields === 'function') {
				api.updateFields(data.fields.slice());
			}
		}, 50);
	}

	$(function () {
		$(document).on('dialogopen', '.gv-fields', syncDialog);
	});
})(jQuery);
