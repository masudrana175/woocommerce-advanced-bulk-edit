<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if (!function_exists('wcabe_is_wpml_active')) {
	/**
	 * Detect WPML (or WooCommerce Multilingual) without relying on the
	 * legacy ICL_SITEPRESS_VERSION/ICL_LANGUAGE_CODE constants, which are
	 * not guaranteed to be defined yet on every request (e.g. early AJAX
	 * calls), and which throw a fatal "undefined constant" Error on PHP 8+
	 * if referenced before WPML sets them up.
	 *
	 * @return bool
	 */
	function wcabe_is_wpml_active() {
		return defined('ICL_SITEPRESS_VERSION') || has_filter('wpml_current_language') || function_exists('icl_object_id');
	}
}

if (!function_exists('wcabe_wpml_current_language')) {
	/**
	 * Forward-compatible replacement for the deprecated ICL_LANGUAGE_CODE
	 * constant. Returns null when WPML isn't active or no language is set.
	 *
	 * @return string|null
	 */
	function wcabe_wpml_current_language() {
		if (!wcabe_is_wpml_active()) {
			return null;
		}
		return apply_filters('wpml_current_language', null);
	}
}

if (!function_exists('wcabe_get_product_translation_ids')) {
	/**
	 * Get the post IDs of every other-language translation of a product
	 * (or product variation), using WPML's supported filter API.
	 *
	 * @param int $product_id
	 * @param bool $is_variation
	 *
	 * @return int[]
	 */
	function wcabe_get_product_translation_ids($product_id, $is_variation = false) {
		if (!wcabe_is_wpml_active()) {
			return array();
		}

		$element_type = $is_variation ? 'post_product_variation' : 'post_product';

		$trid = apply_filters('wpml_element_trid', null, $product_id, $element_type);
		if (empty($trid)) {
			return array();
		}

		$translations = apply_filters('wpml_get_element_translations', null, $trid, $element_type);
		if (!is_array($translations)) {
			return array();
		}

		$translation_ids = array();
		foreach ($translations as $translation) {
			if (empty($translation->element_id)) {
				continue;
			}
			$translation_id = (int) $translation->element_id;
			if ($translation_id === (int) $product_id) {
				continue;
			}
			$translation_ids[] = $translation_id;
		}

		return $translation_ids;
	}
}

if (!function_exists('wcabe_sync_price_to_translations')) {
	/**
	 * WPML/WooCommerce Multilingual only auto-syncs product meta through the
	 * standard wp-admin "Edit Product" save (save_post/woocommerce_process_product_meta).
	 * The bulk editor updates prices directly via the WooCommerce product
	 * object or raw postmeta, so that flow never runs and translated
	 * products are left with their old price. This copies the just-saved
	 * price fields from the main-language product straight onto every
	 * translation so storefronts in other languages show the new price too.
	 *
	 * @param int $product_id The product (or variation) that was just updated.
	 * @param bool $is_variation
	 *
	 * @return void
	 */
	function wcabe_sync_price_to_translations($product_id, $is_variation = false) {
		$translation_ids = wcabe_get_product_translation_ids($product_id, $is_variation);
		if (empty($translation_ids)) {
			return;
		}

		$price_meta_keys = array(
			'_regular_price',
			'_sale_price',
			'_price',
			'_sale_price_dates_from',
			'_sale_price_dates_to',
		);

		foreach ($translation_ids as $translation_id) {
			foreach ($price_meta_keys as $meta_key) {
				$value = get_post_meta($product_id, $meta_key, true);
				if ($value === '') {
					delete_post_meta($translation_id, $meta_key);
				} else {
					update_post_meta($translation_id, $meta_key, $value);
				}
			}

			if (function_exists('wc_delete_product_transients')) {
				wc_delete_product_transients($translation_id);
			}
			clean_post_cache($translation_id);
			wp_cache_delete('product-' . $translation_id, 'products');

			$translated_product = wc_get_product($translation_id);
			if ($translated_product) {
				do_action('woocommerce_update_product', $translation_id, $translated_product);
			}
		}
	}
}
