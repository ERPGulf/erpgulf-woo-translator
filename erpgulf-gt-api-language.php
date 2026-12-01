<?php

/**
 * WooCommerce API calls from ERPNext always get the product categories exactly
 * as they are stored, whatever WP Admin language the API key's user has chosen.
 *
 * WPML answers an API call in the WP Admin language of the user who owns the
 * API key. With that user set to English, every Arabic product came back with
 * the English twin of its categories (17304 "فحمات الفرامل" read as 17331
 * "Brake Pads"), although the database holds the Arabic ones. The ERPNext
 * reconcile report then showed "Categories ✗" on every product.
 *
 * What this file does, for WooCommerce REST calls (/wc/v1, v2, v3) that do not
 * come from a logged-in WP Admin screen:
 *   1. switches WPML to the site default language (or ?lang=xx when given)
 *   2. returns each product's "categories" straight from the database, so the
 *      answer is the same in every language setting
 *
 * WP Admin screens, the cart/checkout Store API and customers are not touched.
 */
if (!defined('ABSPATH'))
    exit;

/**
 * True for a WooCommerce REST call made with an API key (no WP Admin cookie nonce).
 */
function erpgulf_gt_is_api_call($request)
{
    if (!$request instanceof WP_REST_Request) {
        return false;
    }
    if (!preg_match('#^/wc/v\d+/#', $request->get_route())) {
        return false;  // also leaves /wc/store (cart, checkout) alone
    }
    if (!empty($_SERVER['HTTP_X_WP_NONCE']) || !empty($_REQUEST['_wpnonce'])) {
        return false;  // WP Admin screen using cookie login
    }
    return true;
}

/* 1. Run the call in the site default language (or ?lang=xx). */
add_filter('rest_pre_dispatch', 'erpgulf_gt_api_language', 1, 3);

function erpgulf_gt_api_language($result, $server, $request)
{
    if (!erpgulf_gt_is_api_call($request)) {
        return $result;
    }
    $langs = array_keys((array) apply_filters('wpml_active_languages', null, 'skip_missing=0'));
    $want = (string) $request->get_param('lang');
    if (!in_array($want, $langs, true)) {
        $want = apply_filters('wpml_default_language', null);
    }
    if ($want) {
        do_action('wpml_switch_language', $want);
    }
    return $result;
}

/* 2. Product categories exactly as stored in the database. */
add_filter('woocommerce_rest_prepare_product_object', 'erpgulf_gt_api_stored_categories', 999, 3);

function erpgulf_gt_api_stored_categories($response, $product, $request)
{
    if (!erpgulf_gt_is_api_call($request) || !$response instanceof WP_REST_Response) {
        return $response;
    }
    $data = $response->get_data();
    if (!is_array($data) || !array_key_exists('categories', $data)) {
        return $response;
    }
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT t.term_id, t.name, t.slug
           FROM {$wpdb->term_relationships} tr
           JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat'
           JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
          WHERE tr.object_id = %d
          ORDER BY t.term_id",
        $product->get_id()
    ));
    $data['categories'] = array_map(function ($r) {
        return array('id' => (int) $r->term_id, 'name' => $r->name, 'slug' => $r->slug);
    }, (array) $rows);
    $response->set_data($data);
    return $response;
}
