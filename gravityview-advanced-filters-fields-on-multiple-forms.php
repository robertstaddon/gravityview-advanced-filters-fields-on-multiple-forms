<?php
/**
 * Plugin Name:       GravityView Advanced Filters Fields on Multiple Forms
 * Plugin URI:        https://www.abundantdesigns.com
 * Description:       Surfaces Multiple-Forms joined-form fields (and Gravity Flow "Workflow Step") inside GravityKit Advanced Filtering / Query Filters field pickers.
 * Version:           1.0.3
 * Author:            Abundant Designs
 * Author URI:        https://www.abundantdesigns.com
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * Text Domain:       gv-adv-filters-fields-on-multiple-forms
 *
 * @package AbundantDesigns\GVAdvFiltersFieldsOnMultipleForms
 */

declare( strict_types=1 );

namespace AbundantDesigns\GVAdvFiltersFieldsOnMultipleForms;

defined( 'ABSPATH' ) || exit;

const VERSION       = '1.0.3';
const SCRIPT_HANDLE = 'gv-adv-filters-fields-on-multiple-forms-sync';
const PLUGIN_FILE   = __FILE__;

/**
 * Register hooks once required dependencies are loaded.
 */
function bootstrap(): void {
	if ( ! class_exists( '\GFAPI' )
		|| ! function_exists( 'gravityview_get_joined_forms' )
		|| ! function_exists( 'gravityview_get_form_id' )
		|| ! class_exists( '\GravityKit\AdvancedFilter\QueryFilters\QueryFilters' ) ) {
		return;
	}

	// Backfill before merge so the primary form's `workflow_step` row is added before joined-form rows
	// (which may already include their own) are appended.
	add_filter( 'gk/query-filters/field-filters', __NAMESPACE__ . '\\backfill_workflow_step_field_filter', 5, 2 );
	add_filter( 'gk/query-filters/field-filters', __NAMESPACE__ . '\\merge_joined_form_field_filters', 15, 2 );
	add_filter( 'gk/query-filters/field-filters', __NAMESPACE__ . '\\sanitize_field_filters_for_query_filters_ui', 35, 2 );
	add_filter( 'gk/query-filters/forms',         __NAMESPACE__ . '\\append_joined_forms_to_query_filter_forms', 20, 2 );

	add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_visibility_field_list_sync_script', 100 );
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\bootstrap', 30 );

/**
 * Enqueue the Visibility-dialog field-list sync on View edit screens.
 *
 * advanced-filter.js can capture a stale fields closure (and AJAX-refetch unmerged data) before this
 * script runs; the sync script repopulates the open dialog from the merged page payload.
 */
function enqueue_visibility_field_list_sync_script( string $hook ): void {
	if ( ! in_array( $hook, [ 'post.php', 'post-new.php' ], true ) ) {
		return;
	}

	$post = $GLOBALS['post'] ?? null;
	if ( ! $post instanceof \WP_Post || 'gravityview' !== $post->post_type ) {
		return;
	}

	$deps = [ 'jquery' ];
	if ( wp_script_is( 'gravityview_adv_filter_admin', 'registered' ) ) {
		$deps[] = 'gravityview_adv_filter_admin';
	}

	wp_enqueue_script(
		SCRIPT_HANDLE,
		plugins_url( 'assets/js/visibility-field-list-sync.js', PLUGIN_FILE ),
		$deps,
		VERSION,
		true
	);
}

/**
 * Resolve the GravityView post ID for the current request (initial load and admin-ajax).
 */
function resolve_view_post_id(): int {
	global $post;

	if ( $post instanceof \WP_Post && 'gravityview' === $post->post_type && $post->ID > 0 ) {
		return (int) $post->ID;
	}

	foreach ( [ 'post', 'post_ID' ] as $key ) {
		if ( isset( $_REQUEST[ $key ] ) ) {
			$pid = (int) $_REQUEST[ $key ];
			if ( $pid > 0 && 'gravityview' === get_post_type( $pid ) ) {
				return $pid;
			}
		}
	}

	if ( defined( 'DOING_AJAX' ) && DOING_AJAX && ! empty( $_SERVER['HTTP_REFERER'] ) ) {
		$query = wp_parse_url( wp_unslash( (string) $_SERVER['HTTP_REFERER'] ), PHP_URL_QUERY );
		if ( is_string( $query ) && '' !== $query ) {
			parse_str( $query, $qs );
			if ( ! empty( $qs['post'] ) ) {
				$pid = (int) $qs['post'];
				if ( $pid > 0 && 'gravityview' === get_post_type( $pid ) ) {
					return $pid;
				}
			}
		}
	}

	return 0;
}

/**
 * Append each Multiple-Forms joined form's Query Filter rows to the primary form's pipeline.
 *
 * @param mixed $field_filters
 * @param mixed $form_id
 * @return array
 */
function merge_joined_form_field_filters( $field_filters, $form_id ): array {
	if ( ! is_array( $field_filters ) ) {
		return [];
	}

	$pipeline_form_id = (int) $form_id;
	if ( $pipeline_form_id <= 0 ) {
		return $field_filters;
	}

	$view_post_id = resolve_view_post_id();
	if ( $view_post_id <= 0 ) {
		return $field_filters;
	}

	$primary_form_id = (int) gravityview_get_form_id( $view_post_id );
	if ( $primary_form_id <= 0 || $pipeline_form_id !== $primary_form_id ) {
		return $field_filters;
	}

	$joined = gravityview_get_joined_forms( $view_post_id );
	if ( empty( $joined ) ) {
		return $field_filters;
	}

	foreach ( $joined as $gf_form_obj ) {
		if ( ! is_object( $gf_form_obj ) || empty( $gf_form_obj->ID ) ) {
			continue;
		}
		$joined_id = (int) $gf_form_obj->ID;
		if ( $joined_id === $primary_form_id ) {
			continue;
		}

		// Prefer the in-memory form array on the GV form object; fall back to GFAPI to avoid silently
		// dropping joined forms whose object doesn't carry the full structure.
		$form_array = ( is_array( $gf_form_obj->form ?? null )
			&& ! empty( $gf_form_obj->form['id'] )
			&& isset( $gf_form_obj->form['fields'] ) )
				? $gf_form_obj->form
				: \GFAPI::get_form( $joined_id );

		if ( ! is_array( $form_array ) || empty( $form_array['id'] ) ) {
			continue;
		}

		try {
			$extra = \GravityKit\AdvancedFilter\QueryFilters\QueryFilters::create()
				->with_form( $form_array )
				->get_field_filters();
		} catch ( \Throwable $e ) {
			continue;
		}

		if ( is_array( $extra ) && [] !== $extra ) {
			$field_filters = array_merge( $field_filters, $extra );
		}
	}

	return $field_filters;
}

/**
 * Add a Gravity Flow "Workflow Step" row when the form has active steps but it isn't already present.
 *
 * @param mixed $field_filters
 * @param mixed $form_id
 * @return array
 */
function backfill_workflow_step_field_filter( $field_filters, $form_id ): array {
	if ( ! is_array( $field_filters ) ) {
		return [];
	}
	$form_id = (int) $form_id;
	if ( $form_id <= 0 || ! class_exists( '\Gravity_Flow_API' ) ) {
		return $field_filters;
	}
	if ( in_array( 'workflow_step', array_column( $field_filters, 'key' ), true ) ) {
		return $field_filters;
	}

	$raw = ( new \Gravity_Flow_API( $form_id ) )->get_steps();
	if ( empty( $raw ) ) {
		return $field_filters;
	}

	$step_choices = [];
	foreach ( $raw as $step ) {
		if ( ! is_object( $step ) || ! method_exists( $step, 'is_active' ) || ! $step->is_active() ) {
			continue;
		}
		$step_choices[] = [
			'value' => (string) $step->get_id(),
			'text'  => $step->get_name(),
		];
	}

	if ( [] === $step_choices ) {
		return $field_filters;
	}

	$field_filters[] = [
		'key'             => 'workflow_step',
		'text'            => __( 'Workflow Step', 'gravityflow' ),
		'operators'       => [ 'is', 'isnot' ],
		'values'          => $step_choices,
		'preventMultiple' => false,
	];

	return $field_filters;
}

/**
 * Normalize filter rows for the Query Filters Svelte UI:
 *  - cast `form_id` to int (Svelte uses strict equality after JSON round-trips).
 *  - drop empty `filters` arrays so the row isn't routed into the wrong optgroup.
 *
 * @param mixed $field_filters
 * @param mixed $_pipeline_form_id
 * @return array
 */
function sanitize_field_filters_for_query_filters_ui( $field_filters, $_pipeline_form_id ): array {
	if ( ! is_array( $field_filters ) ) {
		return [];
	}
	return sanitize_field_filter_rows_recursive( $field_filters );
}

/**
 * @param array<int|string, mixed> $rows
 * @return array<int|string, mixed>
 */
function sanitize_field_filter_rows_recursive( array $rows ): array {
	foreach ( $rows as &$row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		if ( isset( $row['form_id'] ) && is_numeric( $row['form_id'] ) ) {
			$row['form_id'] = (int) $row['form_id'];
		}
		if ( array_key_exists( 'filters', $row ) && is_array( $row['filters'] ) && [] === $row['filters'] ) {
			unset( $row['filters'] );
		} elseif ( ! empty( $row['filters'] ) && is_array( $row['filters'] ) ) {
			$row['filters'] = sanitize_field_filter_rows_recursive( $row['filters'] );
		}
	}
	unset( $row );
	return $rows;
}

/**
 * Append joined forms to the Query Filters "Select form" list when editing a Multi-Form View whose
 * primary form matches the pipeline form.
 *
 * @param array $forms
 * @param mixed $primary_form_id
 * @return array
 */
function append_joined_forms_to_query_filter_forms( array $forms, $primary_form_id ): array {
	if ( ! is_admin() ) {
		return $forms;
	}

	global $post;
	if ( ! $post instanceof \WP_Post || 'gravityview' !== $post->post_type ) {
		return $forms;
	}

	if ( (int) gravityview_get_form_id( $post->ID ) !== (int) $primary_form_id ) {
		return $forms;
	}

	$joined = gravityview_get_joined_forms( $post->ID );
	if ( empty( $joined ) ) {
		return $forms;
	}

	$existing_ids = array_map(
		static function ( $row ) {
			return isset( $row['id'] ) && is_numeric( $row['id'] ) ? (int) $row['id'] : 0;
		},
		$forms
	);

	foreach ( $joined as $gf_form_obj ) {
		if ( ! is_object( $gf_form_obj ) || empty( $gf_form_obj->ID ) ) {
			continue;
		}
		$id = (int) $gf_form_obj->ID;
		if ( $id <= 0 || in_array( $id, $existing_ids, true ) ) {
			continue;
		}
		$title          = isset( $gf_form_obj->form['title'] ) ? (string) $gf_form_obj->form['title'] : '';
		$forms[]        = [
			'id'    => $id,
			'title' => '' !== $title ? $title : sprintf( 'Form %d', $id ),
		];
		$existing_ids[] = $id;
	}

	return $forms;
}
