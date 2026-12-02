<?php
/**
 * SLW Product Rest Class
 *
 * @since 1.1.4
 */

namespace SLW\SRC\Classes;

use SLW\SRC\Helpers\SlwWpmlHelper;

if ( !defined( 'WPINC' ) ) {
	die;
}

if(!class_exists('SlwProductRest')) {

	class SlwProductRest
	{

		/**
		 * Construct.
		 *
		 * @since 1.1.4
		 */
		public function __construct()
		{
			add_action('rest_api_init', array($this, 'rest_api_init'));
		}

		/**
		 * Create REST field
		 * 
		 * @since 1.1.4
		 */
		public function rest_api_init()
		{
			$this->register_locations_routes();
			register_rest_field('product', SlwLocationTaxonomy::$tax_plural_name, array(
				'get_callback'    => array($this, 'product_get_callback'),
				'update_callback' => array($this, 'product_update_callback'),
				'schema' => null,
			));

			register_rest_field('product_variation', SlwLocationTaxonomy::$tax_plural_name, array(
				'get_callback'    => array($this, 'product_get_callback'),
				'update_callback' => array($this, 'product_update_callback'),
				'schema' => null,
			));
		}

		/**
		 * Register wc/v3/locations (GET list, GET single, PUT/POST update)
		 *
		 * @since 3.2.0
		 */
		public function register_locations_routes()
		{
			$perm = function() { return current_user_can('manage_woocommerce'); };
			register_rest_route('wc/v3', '/locations', array(
				'methods' => 'GET', 'callback' => array($this, 'locations_get'), 'permission_callback' => $perm,
			));
			register_rest_route('wc/v3', '/locations/(?P<id>[\\d]+)', array(
				array('methods' => 'GET', 'callback' => array($this, 'locations_get'), 'permission_callback' => $perm),
				array('methods' => 'PUT,PATCH,POST', 'callback' => array($this, 'locations_update'), 'permission_callback' => $perm),
			));
		}

		private function location_data($term)
		{
			return array(
				'id' => $term->term_id, 'name' => $term->name, 'slug' => $term->slug,
				'description' => $term->description, 'parent' => $term->parent, 'count' => $term->count,
				'status' => (bool) get_term_meta($term->term_id, 'slw_location_status', true),
			);
		}

		public function locations_get($request)
		{
			$tax = SlwLocationTaxonomy::$tax_singular_name;
			if ($request['id']) {
				$term = get_term((int) $request['id'], $tax);
				if (!$term || is_wp_error($term)) {
					return new \WP_Error('slw_location_invalid', __('Invalid location.', 'stock-locations-for-woocommerce'), array('status' => 404));
				}
				return rest_ensure_response($this->location_data($term));
			}
			$terms = get_terms(array('taxonomy' => $tax, 'hide_empty' => false));
			if (is_wp_error($terms)) { return $terms; }
			return rest_ensure_response(array_map(array($this, 'location_data'), $terms));
		}

		public function locations_update($request)
		{
			$tax = SlwLocationTaxonomy::$tax_singular_name;
			$id = (int) $request['id'];
			$term = get_term($id, $tax);
			if (!$term || is_wp_error($term)) {
				return new \WP_Error('slw_location_invalid', __('Invalid location.', 'stock-locations-for-woocommerce'), array('status' => 404));
			}
			$args = array();
			foreach (array('name', 'slug', 'description') as $f) {
				if (null !== $request->get_param($f)) { $args[$f] = sanitize_text_field($request->get_param($f)); }
			}
			if ($args) {
				$res = wp_update_term($id, $tax, $args);
				if (is_wp_error($res)) { return $res; }
			}
			if (null !== $request->get_param('status')) {
				update_term_meta($id, 'slw_location_status', rest_sanitize_boolean($request->get_param('status')) ? 1 : 0);
			}
			return rest_ensure_response($this->location_data(get_term($id, $tax)));
		}

		/**
		 * Get product callback
		 * 
		 * @since 1.1.4
		 * 
		 * @param $post
		 * @return mixed
		 */
		public function product_get_callback( $post, $attr, $request, $object_type )
		{
			$terms = array();

			$product_id = SlwWpmlHelper::object_id( $post['id'] );

			// Get parent post ID
			// This is either the current product or its parent_id
			$parentPostId = ($object_type === 'product_variation') ? wp_get_post_parent_id($product_id) : $product_id;

			// Get terms
			foreach (wp_get_post_terms($parentPostId, SlwLocationTaxonomy::$tax_singular_name, array('meta_key'=>'slw_location_status', 'meta_value'=>true, 'meta_compare'=>'=')) as $term) {
				$terms[] = array(
					'id'        => $term->term_id,
					'name'      => $term->name,
					'slug'      => $term->slug,
					'quantity'  => get_post_meta($post['id'], '_stock_at_' . $term->term_id, true)
				);
			}

			return $terms;
		}

		/**
		 * Update product callback
		 * 
		 * @since 1.1.4
		 * 
		 * @param $post
		 * @param $request
		 */
		public function product_update_callback( $values, $post, $attr, $request, $object_type )
		{
			
			// Data is not valid or empty, nothing to do
			if (!is_array($values) || !sizeof($values)) {
				return;
			}

			// Get post ID, important we use this and not ->id,
			// as this will return the correct variation ID if required
			$postId = SlwWpmlHelper::object_id( $post->get_id() );

			// Get parent post ID
			// This is either the current product or its parent_id
			
			$parentPostId = ($object_type === 'product_variation') ? $post->get_parent_id() : $postId;
			wc_slw_logger('debug', '$postId: '.$postId.', $parentPostId: '.$parentPostId);
			$stockLocationTermIds = array();

			$totalQuantity = 0;

			if (sizeof($values)) {
                foreach ($values as $location) {
                    $locationId = (isset($location['id'])) ? absint($location['id']) : get_term_by('slug', $location['slug'], SlwLocationTaxonomy::$tax_singular_name)->term_id;
                    
					
					if (isset($location['quantity'])){
						$quantity = (isset($location['quantity'])) ? $location['quantity'] : 0;
                        $stockLocationTermIds[] = $locationId;
                        update_post_meta($postId, '_stock_at_' . $locationId, $quantity);
                        $totalQuantity += $quantity;
                    }
                }
            } else {
			    // TODO: look at clearing old stock meta to keep things clean
            }

			// Update product stock
			if( $totalQuantity != 0 ) {
				//$product = wc_get_product($parentPostId);
				//wc_update_product_stock( $product, $totalQuantity, 'set', false );
				
				slw_update_product_stock_status( $parentPostId, $totalQuantity );
			}
			
			

			// Set terms
			wp_set_object_terms($parentPostId, (sizeof($values)) ? $stockLocationTermIds : null, SlwLocationTaxonomy::$tax_singular_name);
			
		}

	}

}
