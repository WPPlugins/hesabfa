<?php

if (!defined('ABSPATH')) {
    exit;
}

include_once( plugin_dir_path( __DIR__ ) . 'services/HesabfaLogService.php' );
include_once( plugin_dir_path( __DIR__ ) . 'services/HesabfaPerformanceMonitor.php' );
include_once( plugin_dir_path( __DIR__ ) . 'partials/hesabfa-adaptaion-plugins.php' );
include_once( plugin_dir_path( __DIR__ ) . 'partials/hesabfa-admin-functions.php' );
class hesabfa_Setting {
    public static $hesabfaAdaptaionPlugins;
    public static $hesabfaAdminFunctions;
    public static $hesabfaApi;

    public static function init() {
        self::$hesabfaAdaptaionPlugins = new Hesabfa_Adaptaion_Plugins();
        self::$hesabfaAdminFunctions = new hesabfa_Admin_Functions();
        self::$hesabfaApi = new hesabfa_Api();

        foreach (['home', 'catalog', 'customers', 'invoice', 'payment', 'export', 'sync', 'log'] as $tab) {
            $hook = 'hesabfa_' . $tab . '_setting';
            add_action($hook, hesabfa_Loader::guard([self::class, $hook]));
        }
        foreach (['catalog', 'customers', 'invoice', 'payment', 'api'] as $tab) {
            $hook = 'hesabfa_' . $tab . '_setting_save_field';
            add_action($hook, hesabfa_Loader::guard([self::class, $hook]));
        }
        add_action('hesabfa_home_setting_save_field', hesabfa_Loader::guard([self::class, 'hesabfa_home_setting_save_field']));
    }

    public static function hesabfa_home_setting() {
        self::hesabfa_api_setting();
        self::webhook_slots_card();
        ?>
        <details class="hesabfa-card hesabfa-tools">
            <summary><?php esc_html_e('Install or delete plugin data', 'hesabfa'); ?></summary>
            <p class="hesabfa-p"><?php esc_html_e('Deleting plugin data permanently removes all connections between store and Hesabfa records, plus plugin settings. Installing plugin data restores the plugin\'s default settings and, if the old Hesabfa plugin\'s link table is found on this site, migrates its order/customer/product links into this plugin.', 'hesabfa'); ?></p>
            <button type="button" class="button" id="hesabfa-install-plugin-data"><?php esc_html_e('Install plugin data', 'hesabfa'); ?></button>
            <button type="button" class="button hesabfa-btn-danger" id="hesabfa-clear-plugin-data"><?php esc_html_e('Delete plugin data', 'hesabfa'); ?></button>
            <div class="hesabfa-progress" id="hesabfaInstallPluginDataProgress">
                <div class="hesabfa-progress-bar" id="hesabfaInstallPluginDataProgressBar" role="progressbar" style="width: 0%;" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
            </div>
        </details>
        <?php
    }

	public static function hesabfa_catalog_setting_fields() {
		$warehouses = hesabfa_Setting::hesabfa_get_warehouses();
		$priceLists = hesabfa_Setting::hesabfa_get_price_lists();

		$fields[] = array(
			'title' => __( 'Catalog Settings', 'hesabfa' ),
			'type'  => 'title',
			'desc'  => '',
			'id'    => 'catalog_options'
		);

		$fields[] = array(
			'title'   => __( 'Update Price', 'hesabfa' ),
			'desc'    => __( 'Update Price after change in Hesabfa', 'hesabfa' ),
			'id'      => 'hesabfa_item_update_price',
			'help'    => __( 'When a product\'s price is changed in Hesabfa, the new price is also applied to the matching product in your store.', 'hesabfa' ),
			'default' => 'no',
			'type'    => 'checkbox'
		);

		$fields[] = array(
			'title'   => __( 'Update Quantity', 'hesabfa' ),
			'desc'    => __( 'Update Quantity after change in Hesabfa', 'hesabfa' ),
			'id'      => 'hesabfa_item_update_quantity',
			'help'    => __( 'When a product\'s stock is changed in Hesabfa, the stock of the matching product in your store is updated too.', 'hesabfa' ),
			'default' => 'no',
			'type'    => 'checkbox'
		);

		$fields[] = array(
			'title'   => __( 'Webhook fallback sync', 'hesabfa' ),
			'desc'    => __( "Check Hesabfa for missed changes every 20 minutes, even when webhooks are arriving.", 'hesabfa' ),
			'id'      => 'hesabfa_webhook_fallback_sync',
			'help'    => __( 'Uses WordPress cron to recover missed price and stock changes. Keeping it on is recommended.', 'hesabfa' ),
			'default' => 'yes',
			'type'    => 'checkbox'
		);

		$fields[] = array(
			'title'   => __( 'Inactive Hesabfa items', 'hesabfa' ),
			'desc'    => __( 'Do not import items that are inactive in Hesabfa when importing products into the store', 'hesabfa' ),
			'id'      => 'hesabfa_import_skip_inactive_items',
			'help'    => __( 'When importing products from Hesabfa into the store, items that are inactive in Hesabfa are skipped so they do not appear in your shop.', 'hesabfa' ),
			'default' => 'yes',
			'type'    => 'checkbox'
		);

		$fields[] = array(
			'title'   => __( "Update product's quantity based on", 'hesabfa' ),
			'id'      => 'hesabfa_item_update_quantity_based_on',
			'help'    => __( 'Choose a warehouse to use only that warehouse\'s stock as the product stock in the store. Choose "Accounting quantity" to use the total stock of all warehouses.', 'hesabfa' ),
			'type'    => 'select',
			'options' => $warehouses,
			'class' => 'input-text'
		);

		$fields[] = array(
			'title'   => __( "Sync product's price with price list", 'hesabfa' ),
			'desc'    => __( 'Choose which Hesabfa price list stays in sync with the WooCommerce product price. Only that price list is updated when the product price changes in WooCommerce, and only that price list is used to update the WooCommerce price when it changes in Hesabfa.', 'hesabfa' ),
			'id'      => 'hesabfa_item_price_list',
			'help'    => __( 'An item in Hesabfa can have several price lists. Only the price list you choose here is kept in sync with the WooCommerce price, in both directions.', 'hesabfa' ),
			'type'    => 'select',
			'options' => $priceLists,
			'class' => 'input-text'
		);

        $fields[] = array(
            'title'   => __( 'Advanced sync behavior', 'hesabfa' ),
            'desc'    => __( 'Remove The Titles for Attributes When Saving Product To Hesabfa', 'hesabfa' ),
            'id'      => 'hesabfa_remove_attributes_titles',
            'help'    => __( 'For variable products, the name sent to Hesabfa contains only the attribute values (e.g. "Shirt - Red, XL") instead of "Shirt - Color: Red, Size: XL".', 'hesabfa' ),
            'default' => 'no',
            'type'    => 'checkbox',
            'checkboxgroup' => 'start'
        );

        $fields[] = array(
            'title'   => "",
            'desc'    => __( 'Do not update purchase and sales titles in hesabfa', 'hesabfa' ),
            'id'      => 'hesabfa_do_not_update_titles_in_hesabfa',
            'help'    => __( 'Keeps the purchase and sales titles you set in Hesabfa. Saving a product in the store will not replace them with the product name.', 'hesabfa' ),
            'default' => 'no',
            'type'    => 'checkbox',
            'checkboxgroup' => ''
        );

        $fields[] = array(
            'title'   => "",
            'desc'    => __( 'Do not submit product in Hesabfa automatically by saving product in woocommerce', 'hesabfa' ),
            'id'      => 'hesabfa_do_not_submit_product_automatically',
            'help'    => __( 'Saving a product in WooCommerce will not send it to Hesabfa. You will need to send products to Hesabfa manually.', 'hesabfa' ),
            'default' => 'no',
            'type'    => 'checkbox',
            'checkboxgroup' => ''
        );

        $fields[] = array(
            'title'   => "",
            'desc'    => __( 'Do not update product price in Hesabfa by editing product in woocommerce', 'hesabfa' ),
            'id'      => 'hesabfa_do_not_update_product_price_in_hesabfa',
            'help'    => __( 'Changing a product\'s price in WooCommerce will not change its price in Hesabfa. Useful when prices are managed only in Hesabfa.', 'hesabfa' ),
            'default' => 'no',
            'type'    => 'checkbox',
            'checkboxgroup' => ''
        );

        $fields[] = array(
            'title'   => "",
            'desc'    => __( 'Do not update product barcode in Hesabfa by saving product in woocommerce', 'hesabfa' ),
            'id'      => 'hesabfa_do_not_update_product_barcode_in_hesabfa',
            'help'    => __( 'Saving a product in WooCommerce will not change the item\'s barcode in Hesabfa.', 'hesabfa' ),
            'default' => 'no',
            'type'    => 'checkbox',
            'checkboxgroup' => ''
        );

        $fields[] = array(
            'title'   => "",
            'desc'    => __( 'Do not update product category in Hesabfa by saving product in woocommerce', 'hesabfa' ),
            'id'      => 'hesabfa_do_not_update_product_category_in_hesabfa',
            'help'    => __( 'Saving a product in WooCommerce will not change the item\'s category in Hesabfa.', 'hesabfa' ),
            'default' => 'no',
            'type'    => 'checkbox',
            'checkboxgroup' => ''
        );

        $fields[] = array(
            'title'   => "",
            'desc'    => __( 'Do not update product code in Hesabfa by saving product in woocommerce', 'hesabfa' ),
            'id'      => 'hesabfa_do_not_update_product_product_code_in_hesabfa',
            'help'    => __( 'Saving a product in WooCommerce will not change the item\'s product code field in Hesabfa.', 'hesabfa' ),
            'default' => 'no',
            'type'    => 'checkbox',
            'checkboxgroup' => 'end'
        );

        $fields[] = array(
            'title'   => __( 'Invoice', 'hesabfa' ),
            'desc'    => __( 'Set Special Sale as Discount in invoice (uses the regular price at the time of the order)', 'hesabfa' ),
            'id'      => 'hesabfa_set_special_sale_as_discount',
            'help'    => __( 'If a product is on sale, the invoice line uses the regular price and the difference from the sale price is recorded as a discount.', 'hesabfa' ),
            'default' => 'no',
            'type'    => 'checkbox'
        );

		$options_to_update_sale_price    = array();
		$options_to_update_sale_price[0] = __( "The Sale price does not change", 'hesabfa' );
		$options_to_update_sale_price[1] = __( "The Sale price gets removed", 'hesabfa' );
		$options_to_update_sale_price[2] = __( "The sale price get changes in proportion to the regular price", 'hesabfa' );

		$fields[] = array(
			'title'   => __( "Update sale price", 'hesabfa' ),
			'id'      => 'hesabfa_item_update_sale_price',
			'help'    => __( 'What should happen to the WooCommerce sale price when the product\'s price changes in Hesabfa.', 'hesabfa' ),
			'default' => '0',
			'type'    => 'select',
			'options' => $options_to_update_sale_price,
            'class' => 'input-text'
		);

        $fields[] = array(
            'title'   => __( 'Product note', 'hesabfa' ),
            'desc'    => __( 'Show a note field on the product page for the customer to fill in (e.g. "cut in one piece"). Sent as that product\'s line note (notes) in the warehouse receipt saved to Hesabfa - not the invoice.', 'hesabfa' ),
            'id'      => 'hesabfa_item_note_checkbox',
            'help'    => __( 'Adds a note box to product pages. What the customer writes is saved with that product in the warehouse receipt in Hesabfa.', 'hesabfa' ),
            'default' => 'no',
            'type'    => 'checkbox',
            'checkboxgroup' => 'start'
        );

        $fields[] = array(
            'title'   => "",
            'desc'    => __( 'Require the customer to fill in the note before adding the product to cart', 'hesabfa' ),
            'id'      => 'hesabfa_item_note_isRequired',
            'help'    => __( 'The customer cannot add the product to the cart until the note is filled in. Works only when the product note is enabled.', 'hesabfa' ),
            'default' => 'no',
            'type'    => 'checkbox',
            'checkboxgroup' => 'end'
        );

		$fields[] = array( 'type' => 'sectionend', 'id' => 'catalog_options' );

		return $fields;
	}

	public static function hesabfa_catalog_setting() {
		$ssbhesabf_setting_fields = self::hesabfa_catalog_setting_fields();
		$Html_output = new hesabfa_Html_output();
		?>
		<?php hesabfa_Html_output::card_start(); ?>
        <form id="hesabfa_form" enctype="multipart/form-data" action="" method="post">
			<?php $Html_output->init( $ssbhesabf_setting_fields ); ?>
            <p class="submit hesabfa-p mb-0">
                <input type="hidden" name="hesabfa_api_nonce" value="<?php echo esc_attr( wp_create_nonce('hesabfa_api_nonce') ); ?>">
                <input type="submit" name="hesabfa_integration" class="button-primary"
                       value="<?php esc_attr_e( 'Save changes', 'hesabfa' ); ?>"/>
            </p>
        </form>
		<?php hesabfa_Html_output::card_end(); ?>
		<?php
	}

	public static function hesabfa_catalog_setting_save_field() {
		$ssbhesabf_setting_fields = self::hesabfa_catalog_setting_fields();
		$Html_output = new hesabfa_Html_output();
		$Html_output->save_fields( $ssbhesabf_setting_fields );
	}

	public static function hesabfa_customers_setting_fields() {
		$fields[] = array(
			'title' => __( 'Customers Settings', 'hesabfa' ),
			'type'  => 'title',
			'desc'  => '',
			'id'    => 'customer_options'
		);

		$fields[] = array(
			'title'   => __( 'Update Customer Address', 'hesabfa' ),
			'desc'    => __( 'Choose when update Customer address in Hesabfa.', 'hesabfa' ),
			'id'      => 'hesabfa_contact_address_status',
			'help'    => __( 'Which address of the order is saved as the customer\'s address in Hesabfa: the billing (invoice) address or the delivery address.', 'hesabfa' ),
			'type'    => 'select',
			'options' => array(
				'2' => __( 'update address with Invoice address', 'hesabfa' ),
				'3' => __( 'update address with Delivery address', 'hesabfa' )
			),
            'class' => 'input-text'
		);

		$fields[] = array(
			'title'   => __( 'Customer\'s Group', 'hesabfa' ),
			'desc'    => __( 'Enter a Customer\'s Group in Hesabfa', 'hesabfa' ),
			'id'      => 'hesabfa_contact_node_family',
			'help'    => __( 'Customers created in Hesabfa are placed in this group (under People). Write the name exactly as you want it to appear in Hesabfa.', 'hesabfa' ),
			'type'    => 'text',
			'default' => 'مشتریان فروشگاه آنلاین',
            'class' => 'input-text'
		);

		$fields[] = array(
			'title'   => __( 'Save Customer\'s group', 'hesabfa' ),
			'desc'    => __( 'Automatically save Customer\'s group in hesabfa', 'hesabfa' ),
			'id'      => 'hesabfa_contact_automatic_save_node_family',
			'help'    => __( 'If turned off, customers are saved in Hesabfa without a group and the group above is ignored.', 'hesabfa' ),
			'default' => 'yes',
			'type'    => 'checkbox'
		);
		$fields[] = array(
			'title'   => __( 'Customer\'s detail auto save and update', 'hesabfa' ),
			'desc'    => __( 'Save and update Customer\'s detail automatically in hesabfa', 'hesabfa' ),
			'id'      => 'hesabfa_contact_automatically_save_in_hesabfa',
			'help'    => __( 'When a customer registers or changes their account details in the store, they are created or updated as a contact in Hesabfa automatically.', 'hesabfa' ),
			'type'    => 'checkbox',
			'default' => 'yes'
		);
		$fields[] = array(
			'title'   => __( 'Check Customer\'s mobile and national code', 'hesabfa' ),
			'desc'    => __( 'Check the customer\'s mobile and national code match.', 'hesabfa' ),
			'id'      => 'hesabfa_contact_check_mobile_and_national_code',
			'help'    => __( 'At checkout, checks that the national code belongs to the owner of the entered mobile number. The national code field must be shown at checkout.', 'hesabfa' ),
			'type'    => 'checkbox',
			'default' => 'no'
		);
		$fields[] = array(
			'title'   => __( 'Copy customer\'s phone', 'hesabfa' ),
			'desc'    => __( 'Copy customer\'s phone into mobile field in hesabfa.', 'hesabfa' ),
			'id'      => 'hesabfa_copy_contact_phone_in_mobile',
			'help'    => __( 'The phone number the customer enters is also saved in the Mobile field of the contact in Hesabfa.', 'hesabfa' ),
			'type'    => 'checkbox',
			'default' => 'no'
		);

		$fields[] = array( 'type' => 'sectionend', 'id' => 'customer_options' );

		return $fields;
	}

	public static function hesabfa_customers_setting() {

		$ssbhesabf_setting_fields   = self::hesabfa_customers_setting_fields();

		$add_fields                 = get_option( 'hesabfa_contact_add_additional_checkout_fields_hesabfa', 1 );
		$nationalCodeCheck          = get_option( 'hesabfa_contact_NationalCode_checkbox_hesabfa' ) == 'yes';
		$economicCodeCheck          = get_option( 'hesabfa_contact_EconomicCode_checkbox_hesabfa' ) == 'yes';
		$registrationNumberCheck    = get_option( 'hesabfa_contact_RegistrationNumber_checkbox_hesabfa') == 'yes';
		$websiteCheck               = get_option( 'hesabfa_contact_Website_checkbox_hesabfa') == 'yes';
		$phoneCheck                 = get_option( 'hesabfa_contact_Phone_checkbox_hesabfa') == 'yes';

		$nationalCodeRequired          = get_option( 'hesabfa_contact_NationalCode_isRequired_hesabfa' ) == 'yes';
		$economicCodeRequired          = get_option( 'hesabfa_contact_EconomicCode_isRequired_hesabfa' ) == 'yes';
		$registrationNumberRequired    = get_option( 'hesabfa_contact_RegistrationNumber_isRequired_hesabfa') == 'yes';
		$websiteRequired               = get_option( 'hesabfa_contact_Website_isRequired_hesabfa') == 'yes';
		$phoneRequired                 = get_option( 'hesabfa_contact_Phone_isRequired_hesabfa') == 'yes';

		$nationalCodeMetaName       = get_option( 'hesabfa_contact_NationalCode_text_hesabfa', null ) ;
		$economicCodeMetaName       = get_option( 'hesabfa_contact_EconomicCode_text_hesabfa', null ) ;
		$registrationNumberMetaName = get_option( 'hesabfa_contact_RegistrationNumber_text_hesabfa', null );
		$websiteMetaName            = get_option( 'hesabfa_contact_Website_text_hesabfa', null ) ;
		$phoneMetaName              = get_option( 'hesabfa_contact_Phone_text_hesabfa', null ) ;

		$Html_output = new hesabfa_Html_output();
		?>
		<?php hesabfa_Html_output::card_start(); ?>
        <form id="hesabfa_form" enctype="multipart/form-data" action="" method="post">
			<?php $Html_output->init( $ssbhesabf_setting_fields ); ?>

            <div class="hesabfa-two-col">
                <div class="hesabfa-two-col-label"><?php echo esc_html__( 'Add additional fields to checkout page', 'hesabfa' ) ?><?php hesabfa_Html_output::help_icon( __( 'By Hesabfa: the plugin adds the fields below to the checkout page itself. By postmeta: if another plugin already collects these fields, enter the meta key each one is saved under so it can be read from there.', 'hesabfa' ) ); ?></div>
                <div class="hesabfa-two-col-options">
                    <label class="hesabfa-p">
                        <input type="radio" name="addFieldsRadio" id="flexRadioDefault1" value="1" <?php echo $add_fields == '1' ? 'checked' : '' ?>>
                        <?php echo esc_html__( 'Customer add field to checkout by hesabfa', 'hesabfa' ) ?>
                    </label>
                    <label class="hesabfa-p">
                        <input type="radio" name="addFieldsRadio" id="flexRadioDefault2" value="2" <?php echo $add_fields == '2' ? 'checked' : '' ?>>
                        <?php echo esc_html__( 'Customer add field to checkout by postmeta', 'hesabfa' ) ?>
                    </label>
                </div>
            </div>

            <div class="table-wrapper" style="max-height: 400px;">
                <table class="widefat striped mt-2">
                    <thead>
                        <tr>
                            <th><?php echo esc_html__( 'Show', 'hesabfa' ) ?></th>
                            <th><?php echo esc_html__( 'Required', 'hesabfa' ) ?></th>
                            <th><?php echo esc_html__( 'Title', 'hesabfa' ) ?></th>
                            <th><?php echo esc_html__( 'Meta code in Postmeta', 'hesabfa' ) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td><input type="checkbox" name="nationalCodeCheck" id="nationalCodeCheck" <?php echo $nationalCodeCheck ? 'checked' : '' ?> value="yes"></td>
                            <td><input type="checkbox" name="nationalCodeRequired" id="nationalCodeRequired" <?php echo $nationalCodeRequired ? 'checked' : '' ?> value="yes"></td>
                            <td><?php echo esc_html__( 'National code', 'hesabfa' ) ?></td>
                            <td><input type="text" name="nationalCode" id="nationalCode" value="<?php echo esc_attr($nationalCodeMetaName) ?>" class="contact_text_input regular-text"></td>
                        </tr>
                        <tr>
                            <td><input type="checkbox" name="economicCodeCheck" id="economicCodeCheck" <?php echo $economicCodeCheck ? 'checked' : '' ?> value="yes"></td>
                            <td><input type="checkbox" name="economicCodeRequired" id="economicCodeRequired" <?php echo $economicCodeRequired ? 'checked' : '' ?> value="yes"></td>
                            <td><?php echo esc_html__( 'Economic code', 'hesabfa' ) ?></td>
                            <td><input type="text" name="economicCode" id="economicCode" value="<?php echo esc_attr($economicCodeMetaName) ?>" class="contact_text_input regular-text"></td>
                        </tr>
                        <tr>
                            <td><input type="checkbox" name="registrationNumberCheck" id="registrationNumberCheck" <?php echo $registrationNumberCheck ? 'checked' : '' ?> value="yes"></td>
                            <td><input type="checkbox" name="registrationNumberRequired" id="registrationNumberRequired" <?php echo $registrationNumberRequired ? 'checked' : '' ?> value="yes"></td>
                            <td><?php echo esc_html__( 'Registration number', 'hesabfa' ) ?></td>
                            <td><input type="text" name="registrationNumber" id="registrationNumber" value="<?php echo esc_attr($registrationNumberMetaName) ?>" class="contact_text_input regular-text"></td>
                        </tr>
                        <tr>
                            <td><input type="checkbox" name="websiteCheck" id="websiteCheck" <?php echo $websiteCheck ? 'checked' : '' ?> value="yes"></td>
                            <td><input type="checkbox" name="websiteRequired" id="websiteRequired" <?php echo $websiteRequired ? 'checked' : '' ?> value="yes"></td>
                            <td><?php echo esc_html__( 'Website', 'hesabfa' ) ?></td>
                            <td><input type="text" name="website" id="website" value="<?php echo esc_attr($websiteMetaName) ?>" class="contact_text_input regular-text"></td>
                        </tr>
                        <tr>
                            <td><input type="checkbox" name="phoneCheck" id="phoneCheck" <?php echo $phoneCheck ? 'checked' : '' ?> value="yes"></td>
                            <td><input type="checkbox" name="phoneRequired" id="phoneRequired" <?php echo $phoneRequired ? 'checked' : '' ?> value="yes"></td>
                            <td><?php echo esc_html__( 'Phone', 'hesabfa' ) ?></td>
                            <td><input type="text" name="phone" id="phone" value="<?php echo esc_attr($phoneMetaName) ?>" class="contact_text_input regular-text"></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <p class="submit hesabfa-p mb-0">
                <input type="hidden" name="hesabfa_api_nonce" value="<?php echo esc_attr( wp_create_nonce('hesabfa_api_nonce') ); ?>">
                <input type="submit" name="esabfa_integration" class="button-primary"
                       value="<?php esc_attr_e( 'Save changes', 'hesabfa' ); ?>"/>
            </p>
        </form>
		<?php hesabfa_Html_output::card_end(); ?>
		<?php
	}

	public static function hesabfa_customers_setting_save_field() {
		$ssbhesabf_setting_fields = self::hesabfa_customers_setting_fields();

		if ( empty( $_POST ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) || ! isset( $_POST['hesabfa_api_nonce'] ) || ! is_string( $_POST['hesabfa_api_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['hesabfa_api_nonce'] ) ), 'hesabfa_api_nonce' ) ) {
			wp_die( esc_html__( 'Security check failed', 'hesabfa' ) );
		}

		hesabfaLogService::writeLogStr( "customer settings save" );

		$post = function ( $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The customer settings nonce was verified before this closure was created.
			return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		};

		$add_fields = in_array( $post( 'addFieldsRadio' ), array( '1', '2' ), true ) ? $post( 'addFieldsRadio' ) : '1';
		update_option( 'hesabfa_contact_add_additional_checkout_fields_hesabfa', $add_fields );

		$fieldOptions = array(
			'nationalCode'       => 'NationalCode',
			'economicCode'       => 'EconomicCode',
			'registrationNumber' => 'RegistrationNumber',
			'website'            => 'Website',
			'phone'              => 'Phone',
		);

		foreach ( $fieldOptions as $formKey => $optionKey ) {
			update_option( 'hesabfa_contact_' . $optionKey . '_checkbox_hesabfa', $post( $formKey . 'Check' ) === 'yes' ? 'yes' : '' );
			update_option( 'hesabfa_contact_' . $optionKey . '_isRequired_hesabfa', $post( $formKey . 'Required' ) === 'yes' ? 'yes' : '' );
			if ( isset( $_POST[ $formKey ] ) ) {
				update_option( 'hesabfa_contact_' . $optionKey . '_text_hesabfa', $post( $formKey ) );
			}
		}

		$Html_output = new hesabfa_Html_output();
		$Html_output->save_fields( $ssbhesabf_setting_fields );
	}

    public static function hesabfa_invoice_setting_fields() {
		$projects = hesabfa_Setting::hesabfa_get_projects();
		$salesmen = hesabfa_Setting::hesabfa_get_salesmen();

		$fields[] = array(
			'title' => __( 'Invoice Settings', 'hesabfa' ),
			'type'  => 'title',
			'desc'  => '',
			'id'    => 'invoice_options'
		);

		$fields[] = array(
			'title'   => __( 'Add invoice in which status', 'hesabfa' ),
			'id'      => 'hesabfa_invoice_status',
			'help'    => __( 'The order\'s invoice is saved in Hesabfa when the order reaches one of these statuses. You can select more than one.', 'hesabfa' ),
			'type'    => 'multiselect',
			'options' => array(
				'pending'        => __( 'Pending payment', 'hesabfa' ),
				'processing'     => __( 'Processing', 'hesabfa' ),
				'on-hold'        => __( 'On hold', 'hesabfa' ),
				'completed'      => __( 'Completed', 'hesabfa' ),
				'cancelled'      => __( 'Cancelled', 'hesabfa' ),
				'refunded'       => __( 'Refunded', 'hesabfa' ),
				'failed'         => __( 'Failed', 'hesabfa' ),
				'checkout-draft' => __( 'Draft', 'hesabfa' ),
			),
			'class' => 'input-select'
		);

		$fields[] = array(
			'title'   => __( 'Return sale invoice status', 'hesabfa' ),
			'id'      => 'hesabfa_invoice_return_status',
			'help'    => __( 'When an order reaches one of these statuses, a sales return invoice is saved for it in Hesabfa.', 'hesabfa' ),
			'type'    => 'multiselect',
			'options' => array(
				'pending'        => __( 'Pending payment', 'hesabfa' ),
				'processing'     => __( 'Processing', 'hesabfa' ),
				'on-hold'        => __( 'On hold', 'hesabfa' ),
				'completed'      => __( 'Completed', 'hesabfa' ),
				'cancelled'      => __( 'Cancelled', 'hesabfa' ),
				'refunded'       => __( 'Refunded', 'hesabfa' ),
				'failed'         => __( 'Failed', 'hesabfa' ),
				'checkout-draft' => __( 'Draft', 'hesabfa' ),
			),
			'class' => 'input-select'
		);

		$fields[] = array(
			'title'   => __( "Invoice's Project", 'hesabfa' ),
			'id'      => 'hesabfa_invoice_project',
			'help'    => __( 'Invoices are saved in Hesabfa under this project. Leave it on "Choose" if you do not use projects.', 'hesabfa' ),
			'type'    => 'select',
			'options' => $projects,
			'class' => 'input-text'
		);

		$fields[] = array(
			'title'   => __( "Invoice's Salesman", 'hesabfa' ),
			'id'      => 'hesabfa_invoice_salesman',
			'help'    => __( 'This salesman is set on every invoice saved in Hesabfa.', 'hesabfa' ),
			'type'    => 'select',
			'options' => $salesmen,
			'class' => 'input-text'
		);

        $fields[] = array(
            'title'   => __( "Invoice Salesman Percentage", 'hesabfa' ),
            'id'      => 'hesabfa_invoice_salesman_percentage',
            'help'    => __( 'The salesman\'s commission percentage recorded on each invoice. Applies only when a salesman is selected.', 'hesabfa' ),
            'type'    => 'text',
            'placeholder' => __("Invoice Salesman Percentage", 'hesabfa'),
            'class' => 'input-text',
        );

        $fields[] = array(
            'title' => __('Duplicate check', 'hesabfa'),
            'desc' => __('Check Invoice by Reference in Hesabfa', 'hesabfa'),
            'id' => 'hesabfa_invoice_check_by_reference',
            'help' => __( 'If "check invoice duplication on save by reference" is enabled and an invoice with a duplicate reference exists in Hesabfa, the invoice will be updated instead.', 'hesabfa' ),
            'type' => 'checkbox',
            'default' => 'no',
        );

        $fields[] = array(
            'title' => __('Draft mode', 'hesabfa'),
            'desc' => __('Save invoice in draft mode in Hesabfa', 'hesabfa'),
            'id' => 'hesabfa_invoice_draft_save_in_hesabfa',
            'help' => __( 'Invoices are saved as drafts in Hesabfa so you can review them before they are finalized.', 'hesabfa' ),
            'type' => 'checkbox',
            'default' => 'no',
        );

        $fields[] = array(
            'title' => __('Single contact', 'hesabfa'),
            'desc' => __('Save invoice for only one person', 'hesabfa'),
            'id' => 'hesabfa_invoice_save_for_one_person_in_hesabfa',
            'help' => __( 'All invoices are saved under one fixed contact in Hesabfa (e.g. "Online store customer") instead of a separate contact per customer. Enter that contact\'s code in the next field.', 'hesabfa' ),
            'type' => 'checkbox',
            'default' => 'no',
        );

        $fields[] = array(
            'title' => __('Invoice Contact Code', 'hesabfa'),
            'id' => 'hesabfa_invoice_save_for_one_person_in_hesabfa_code',
            'help' => __( 'The Hesabfa contact code that all invoices are saved under when the fixed invoice contact option is on.', 'hesabfa' ),
            'type' => 'text',
            'placeholder' => __('Invoice Contact Code', 'hesabfa'),
            'class' => 'input-text'
        );

        $fields[] = array(
            'title' => __('Save Freight', 'hesabfa'),
            'id' => 'hesabfa_invoice_freight',
            'help' => __( 'How the order\'s shipping cost is recorded: as the invoice\'s freight amount, as a service line (needs a service code), or in a contact\'s account (needs a contact code).', 'hesabfa' ),
            'type' => 'radio',
            'options' => [
                0 => __("Save as Freight", 'hesabfa'),
                1 => __("Save as a Service", 'hesabfa'),
                2 => __("Save to a Contact's Account", 'hesabfa')
            ]
        );

        $fields[] = array(
            'title' => __('Service Code For Freight', 'hesabfa'),
            'id' => 'hesabfa_invoice_freight_code',
            'help' => __( 'The code of the service you defined in Hesabfa for shipping. Required when shipping is saved as a service.', 'hesabfa' ),
            'type' => 'text',
            'placeholder' => __('Enter Freight Code', 'hesabfa'),
            'class' => 'input-text'
        );

        $fields[] = array(
            'title' => __('Contact Code For Freight', 'hesabfa'),
            'id' => 'hesabfa_invoice_freight_contact_code',
            'help' => __( 'The code of the Hesabfa contact (e.g. the courier) whose account the shipping cost is recorded in. Required when shipping is saved to a contact\'s account.', 'hesabfa' ),
            'type' => 'text',
            'placeholder' => __('Enter Freight Contact Code', 'hesabfa'),
            'class' => 'input-text'
        );

        if(self::$hesabfaAdaptaionPlugins->isDokanActive()){
            $fields[] = array(
                'title'   => __( "Submit invoice base on Dokan orders", 'hesabfa' ),
                'id'      => 'hesabfa_invoice_dokan',
                'help'    => __( 'For Dokan multi-vendor stores: save one invoice for the whole (parent) order, or a separate invoice for each vendor\'s sub-order.', 'hesabfa' ),
                'type'    => 'radio',
                'options' => [0 => __( "Inactive", 'hesabfa' ),
                    1 => __( "Submit parent order", 'hesabfa' ),
                    2 =>  __( "Submit children orders", 'hesabfa' )],
                'default' => 0
            );
        }

		$fields[] = array('type' => 'sectionend', 'id' => 'invoice_options');

		return $fields;
	}

	public static function hesabfa_invoice_setting() {
		$ssbhesabf_setting_fields = self::hesabfa_invoice_setting_fields();
		$Html_output              = new hesabfa_Html_output();
		?>
        <?php
			hesabfa_Html_output::setup_tips( array(
				__( 'Choose at which order status the order invoice should be registered in Hesabfa, and when a sales-return invoice should be registered for an order.', 'hesabfa' ),
				__( 'If you choose to save shipping cost as a service, you must first define a service in Hesabfa and enter its code in the shipping service code field.', 'hesabfa' ),
				__( 'The "save cost as a service" field is for the tax authority (Modian) system.', 'hesabfa' ),
				__( 'Make sure this field is entered correctly so invoice registration does not fail.', 'hesabfa' ),
			), __( 'Invoice setup tips', 'hesabfa' ) );
		?>

		<?php
			if ( get_option( 'hesabfa_invoice_freight' ) == 1 && ! get_option( 'hesabfa_invoice_freight_code' ) )
				hesabfa_Html_output::notice( __( 'The shipping service code is not defined.', 'hesabfa' ), 'error' );
			if ( get_option( 'hesabfa_invoice_save_for_one_person_in_hesabfa' ) == "yes" && ! get_option( 'hesabfa_invoice_save_for_one_person_in_hesabfa_code' ) )
				hesabfa_Html_output::notice( __( 'The fixed contact code for invoices is not defined.', 'hesabfa' ), 'error' );
            if ( get_option( 'hesabfa_invoice_freight' ) == 2 && ! get_option( 'hesabfa_invoice_freight_contact_code' ) )
				hesabfa_Html_output::notice( __( 'The fixed contact code for freight is not defined.', 'hesabfa' ), 'error' );
		?>

		<?php hesabfa_Html_output::card_start(); ?>
        <form id="hesabfa_form" enctype="multipart/form-data" action="" method="post">
			<?php $Html_output->init( $ssbhesabf_setting_fields ); ?>
            <p class="submit hesabfa-p mb-0">
                <input type="hidden" name="hesabfa_api_nonce" value="<?php echo esc_attr( wp_create_nonce('hesabfa_api_nonce') ); ?>">
                <input type="submit" name="hesabfa_integration" class="button-primary"
                       value="<?php esc_attr_e( 'Save changes', 'hesabfa' ); ?>"/>
            </p>
        </form>
		<?php hesabfa_Html_output::card_end(); ?>
		<?php
	}

	public static function hesabfa_invoice_setting_save_field() {
		$ssbhesabf_setting_fields = self::hesabfa_invoice_setting_fields();
		$Html_output              = new hesabfa_Html_output();
		$Html_output->save_fields( $ssbhesabf_setting_fields );
	}

    public static function hesabfa_payment_setting_fields(): array {
        // Keep the -1 sentinel used by getBankCodeByPaymentMethod(), even when one list is unavailable.
        $payInputValue = array( -1 => __( 'Choose', 'hesabfa' ) ) + self::hesabfa_get_banks() + self::hesabfa_get_cashes();

        // Checkout availability filters can depend on a cart or customer session, neither of which exists in wp-admin.
        $available_payment_gateways = array_filter(
            WC()->payment_gateways()->payment_gateways(),
            static function ( $gateway ) {
                return 'yes' === ( $gateway->enabled ?? 'no' ) && is_string( $gateway->id ?? null ) && '' !== $gateway->id;
            }
        );

		$fields[] = array(
			'title' => __( 'Payment methods Settings', 'hesabfa' ),
			'type'  => 'title',
			'desc'  => '',
			'id'    => 'payment_options'
		);

		$fields[] = array(
			'title'   => __( 'Add payment in which status', 'hesabfa' ),
			'id'      => 'hesabfa_payment_status',
			'help'    => __( 'The payment receipt is saved in Hesabfa when the order reaches one of these statuses.', 'hesabfa' ),
			'type'    => 'multiselect',
			'options' => array(
				'pending'        => __( 'Pending payment', 'hesabfa' ),
				'processing'     => __( 'Processing', 'hesabfa' ),
				'on-hold'        => __( 'On hold', 'hesabfa' ),
				'completed'      => __( 'Completed', 'hesabfa' ),
				'cancelled'      => __( 'Cancelled', 'hesabfa' ),
				'refunded'       => __( 'Refunded', 'hesabfa' ),
				'failed'         => __( 'Failed', 'hesabfa' ),
				'checkout-draft' => __( 'Draft', 'hesabfa' ),
			),
            'class' => 'input-select'
		);

        foreach ( $available_payment_gateways as $gateway ) {
            $fields[] = array(
                'title'   => $gateway->title ?: $gateway->id,
                'id'      => 'hesabfa_payment_method_' . $gateway->id,
                'help'    => __( 'The Hesabfa bank or cash account that payments made with this payment method are recorded in.', 'hesabfa' ),
                'type'    => 'select',
                'options' => $payInputValue,
                'class' => 'input-select'
            );
        }

        $fields[] = array( 'type' => 'sectionend', 'id' => 'payment_options' );

        $fields[] = array(
            'title' => __( 'Transaction fee percentage per payment method', 'hesabfa' ),
            'type'  => 'title',
            'desc'  => '',
            'id'    => 'payment_fee_options'
        );

        foreach ( $available_payment_gateways as $gateway ) {
            $fields[] = array(
                /* translators: %s: Payment gateway title. */
                'title'   => sprintf( __( 'Transaction fee percentage for %s', 'hesabfa' ), $gateway->title ?: $gateway->id ),
                'id'      => 'hesabfa_payment_transaction_fee_' . $gateway->id,
                'help'    => __( 'The fee percentage this payment method deducts (e.g. the bank gateway fee). If left at 0, the default fee percentage below is used.', 'hesabfa' ),
                'type'    => 'text',
                'placeholder' => __( 'Enter percentage', 'hesabfa' ),
                'default' => '0',
                'class' => 'input-text'
            );
        }

        if(self::$hesabfaAdaptaionPlugins->isSnappayWoocommerceGatewayActive()) {
            $fields[] = array(
                'title'   => __( 'SnappPay payment', 'hesabfa' ),
                'id'      => 'hesabfa_payment_method_snapppay',
                'help'    => __( 'The Hesabfa bank or cash account that payments made with this payment method are recorded in.', 'hesabfa' ),
                'type'    => 'select',
                'options' => $payInputValue,
                'class' => 'input-select'
            );

            $fields[] = array(
                'title'   => __( 'Transaction fee percentage for SnappPay payment', 'hesabfa' ),
                'id'      => 'hesabfa_payment_transaction_fee_snapppay',
                'help'    => __( 'The fee percentage this payment method deducts (e.g. the bank gateway fee). If left at 0, the default fee percentage below is used.', 'hesabfa' ),
                'type'    => 'text',
                'placeholder' => __( 'Enter percentage', 'hesabfa' ),
                'default' => '0',
                'class' => 'input-text'
            );
        }

        if(self::$hesabfaAdaptaionPlugins->isWoocommercePointofSaleActive()) {
            $fields[] = array(
                'title'   => __( 'WooCommerce Point of Sale plugin', 'hesabfa' ),
                'id'      => 'hesabfa_payment_method_pos',
                'help'    => __( 'The Hesabfa bank or cash account that payments made with this payment method are recorded in.', 'hesabfa' ),
                'type'    => 'select',
                'options' => $payInputValue,
                'class' => 'input-select'
            );

            $fields[] = array(
                'title'   => __( 'Transaction fee percentage for WooCommerce Point of Sale plugin', 'hesabfa' ),
                'id'      => 'hesabfa_payment_transaction_fee_pos',
                'help'    => __( 'The fee percentage this payment method deducts (e.g. the bank gateway fee). If left at 0, the default fee percentage below is used.', 'hesabfa' ),
                'type'    => 'text',
                'placeholder' => __( 'Enter percentage', 'hesabfa' ),
                'default' => '0',
                'class' => 'input-text'
            );
            add_option('hesabfa_woocommerce_point_of_sale_active', '1');
        }

        $fields[] = array(
            'title' => __('Default Payment Gateway By Using this Option, all Invoices Will Have this Payment Gateway as Their Payment Gateway', 'hesabfa'),
            'id' => 'hesabfa_payment_option',
            'help' => __( 'First option: every payment is recorded in the default bank below, whatever the payment method. Second option: each payment method uses the account selected for it above.', 'hesabfa' ),
            'type' => 'radio',
            'options' => [
                'yes' => __("Save Default Bank as the Payment Gateway", "hesabfa"),
                'no' => __("Save Other Payment Methods as the Payment Gateway", "hesabfa"),
            ],
            'default' => 'no'
        );

        $fields[] = array(
            'title' => __('Default Bank Code', 'hesabfa'),
            'id' => 'hesabfa_default_payment_method_code',
            'help' => __( 'The code of the Hesabfa bank used when the default bank option is selected.', 'hesabfa' ),
            'type' => 'text',
            'placeholder' => __('Enter Bank Code', 'hesabfa'),
            'class' => 'input-text'
        );

        $fields[] = array(
            'title'   => __( "Default Invoice Transaction Fee Percentage", 'hesabfa' ),
            'id'      => 'hesabfa_invoice_transaction_fee',
            'help'    => __( 'Used for any payment method whose own fee percentage is empty or 0.', 'hesabfa' ),
            'type'    => 'text',
            'class' => 'input-text',
            'placeholder' => __("Default Invoice Transaction Fee Percentage", 'hesabfa'),
            'default' => '0'
        );

        $fields[] = array(
            'title'   => __( "Submit Cash in Transit", 'hesabfa' ),
            'id'      => 'hesabfa_cash_in_transit',
            'help'    => __( 'Payments are recorded in the "Cash in transit" account in Hesabfa instead of directly in the bank. This account must exist in Hesabfa.', 'hesabfa' ),
            'desc' => __( "Submit Invoice Receipt Cash in Transit", 'hesabfa' ),
            'type'    => 'checkbox',
            'default' => 'no'
        );

        $fields[] = array(
            'title'   => __( "Delete Old Receipts", 'hesabfa' ),
            'id'      => 'hesabfa_delete_old_receipt',
            'help'    => __( 'If the invoice already has receipts in Hesabfa, they are deleted and the new payment is saved, so the invoice is not paid twice. If off, an already paid invoice is left unchanged.', 'hesabfa' ),
            'desc' => __( "Delete Old Receipts When Submiting Invoice", 'hesabfa' ),
            'type'    => 'checkbox',
            'default' => 'no'
        );

		$fields[] = array(
			'title'   => __( "Submit Card Transfer and at Delivery Payment Receipts", 'hesabfa' ),
			'id'      => 'hesabfa_submit_receipt_card',
			'help'    => __( 'By default, no receipt is saved for card transfer and cash on delivery orders, because the money has not been received yet. Turn this on to save receipts for them too.', 'hesabfa' ),
			'desc' => __( "Submit Card Transfer and at Delivery Payment Receipts in Hesabfa", 'hesabfa' ),
			'type'    => 'checkbox',
			'default' => 'no'
		);

		$fields[] = array( 'type' => 'sectionend', 'id' => 'payment_fee_options' );

        // A temporary outage must not reset a gateway to "Choose" when other settings are saved.
        foreach ( $fields as $index => $field ) {
            if ( 'select' !== $field['type'] ) {
                continue;
            }
            $saved = get_option( $field['id'] );
            if ( is_string( $saved ) && preg_match( '/^(bank|cash)[0-9]+$/D', $saved ) && ! isset( $payInputValue[ $saved ] ) ) {
                /* translators: %s: Previously selected payment account code. */
                $fields[ $index ]['options'][ $saved ] = sprintf( __( 'Saved account (%s) is unavailable', 'hesabfa' ), $saved );
            }
        }
		return $fields;
	}

	public static function hesabfa_payment_setting() {
		$ssbhesabf_setting_fields = self::hesabfa_payment_setting_fields();
		$Html_output              = new hesabfa_Html_output();
		?>
        <?php
			hesabfa_Html_output::setup_tips( array(
				__( 'Choose at which status the invoice payment receipt should be registered, and for each payment method, in which bank or cash account the receipt should be registered.', 'hesabfa' ),
				__( 'The default bank is for cases where a WooCommerce payment method is not shown here for any reason. In that case, selecting a bank and its code will register all receipts under that bank.', 'hesabfa' ),
				__( 'A transaction fee percentage can be defined for each payment method (between 1 and 100).', 'hesabfa' ),
				__( 'The default transaction fee percentage applies when a payment method\'s percentage is not defined or is zero.', 'hesabfa' ),
			), __( 'Payment setup tips', 'hesabfa' ) );
		?>

		<?php
			if ( get_option( 'hesabfa_payment_option' ) == 'yes' && ! get_option( 'hesabfa_default_payment_method_code' ) ) {
				hesabfa_Html_output::notice( __( 'The default bank code is not defined.', 'hesabfa' ), 'error' );
			}

			if ( get_option( "hesabfa_cash_in_transit" ) == "yes" || get_option( "hesabfa_cash_in_transit" ) == "1" ) {
				$func                  = new hesabfa_Admin_Functions();
				$cashInTransitFullPath = $func->getCashInTransitFullPath();
				if ( ! $cashInTransitFullPath ) {
					hesabfaLogService::writeLogStr( "Cash in Transit is not Defined in Hesabfa ---- وجوه در راه در حسابفا یافت نشد" );
					hesabfa_Html_output::notice( __( 'Cash in transit was not found in Hesabfa.', 'hesabfa' ), 'error' );
				}
			}
		?>

		<?php hesabfa_Html_output::card_start(); ?>
        <form id="hesabfa_form" enctype="multipart/form-data" action="" method="post">
			<?php $Html_output->init( $ssbhesabf_setting_fields ); ?>
            <p class="submit hesabfa-p mb-0">
                <input type="hidden" name="hesabfa_api_nonce" value="<?php echo esc_attr( wp_create_nonce('hesabfa_api_nonce') ); ?>">
                <input type="submit" name="hesabfa_integration" class="button-primary"
                       value="<?php esc_attr_e( 'Save changes', 'hesabfa' ); ?>"/>
            </p>
        </form>
		<?php hesabfa_Html_output::card_end(); ?>
		<?php
	}

	public static function hesabfa_payment_setting_save_field() {
		$ssbhesabf_setting_fields = self::hesabfa_payment_setting_fields();
		$Html_output              = new hesabfa_Html_output();
		$Html_output->save_fields( $ssbhesabf_setting_fields );
	}

    public static function hesabfa_api_setting_fields() {
		$fields[] = array(
			'title' => '',
			'type'  => 'title',
			'desc'  => '',
			'id'    => 'api_options'
		);

		$fields[] = array(
			'title' => __( 'API Key', 'hesabfa' ),
			'id'    => 'hesabfa_account_api',
			'help'    => __( 'Connects the plugin to your business in Hesabfa. In Hesabfa, go to Settings > Financial Settings > API, copy the API key and paste it here.', 'hesabfa' ),
			'type'  => 'secret',
            'class' => 'input-text'
		);

		$fields[] = array(
			'title' => __( 'Login token', 'hesabfa' ),
			'id'    => 'hesabfa_account_login_token',
			'help'    => __( 'Used together with the API key to log in to your business. You can find it on the same API page in Hesabfa.', 'hesabfa' ),
			'type'  => 'secret',
			'class' => 'input-text'
		);

        $fields[] = array(
            'title' => __( 'API Address', 'hesabfa' ),
            'id'    => 'hesabfa_api_address',
            'help'    => __( 'The Hesabfa server the plugin connects to. If the connection fails, try the other address.', 'hesabfa' ),
            'type'  => 'select',
            'options' => array(
                "0" => "api.hesabfa.com",
                "1" => "api.hesabfa.ir"
            ),
            'class' => 'input-text'
        );

		$fields[] = array( 'type' => 'sectionend', 'id' => 'api_options' );

		return $fields;
	}

	public static function hesabfa_api_setting() {
		if ( get_option( 'hesabfa_webhook_full' ) && ! get_option( 'hesabfa_webhook_released' ) ) {
			$message = get_option( 'hesabfa_webhook_fallback_sync', 'yes' ) === 'yes'
				? __( 'All three webhook slots are occupied. WordPress checks for changes every 20 minutes and retries registration hourly. Free a slot for real-time updates.', 'hesabfa' )
				: __( 'All three webhook slots are occupied and fallback sync is off. Enable fallback sync or free a slot and save the API settings again.', 'hesabfa' );
			hesabfa_Html_output::notice( $message, 'warning' );
		}
		$businessInfo   = self::getSubscriptionInfo();
		$isBusinessInfo = false;
		if ( !empty($businessInfo['expireDate']) && strtotime($businessInfo['expireDate']) !== false ) {
			$isBusinessInfo = true;
			$expireDate     = strtotime( $businessInfo["expireDate"] );
			$expireDateStr  = gmdate( "Y/m/d", $expireDate );
		}

        $hasCredentials = get_option('hesabfa_account_api') && get_option('hesabfa_account_login_token');
        ?>
        <div class="hesabfa-home">
            <section class="hesabfa-card hesabfa-connection">
                <div class="hesabfa-connection-intro">
                    <h1><?php esc_html_e('Connect your store to Hesabfa', 'hesabfa'); ?></h1>
                    <p><?php esc_html_e('In your Hesabfa business, open Financial settings and select API to copy the key and login token.', 'hesabfa'); ?></p>
                </div>
                <form id="hesabfa_form" enctype="multipart/form-data" action="" method="post">
                    <?php hesabfa_Html_output::init(self::hesabfa_api_setting_fields()); ?>
                    <input type="hidden" name="hesabfa_api_nonce" value="<?php echo esc_attr(wp_create_nonce('hesabfa_api_nonce')); ?>">
                    <p class="submit hesabfa-p mb-0">
                        <input type="submit" name="hesabfa_integration" class="button-primary"
                               value="<?php esc_attr_e('Save connection settings', 'hesabfa'); ?>"/>
                    </p>
                </form>
            </section>
            <aside class="hesabfa-side">
                <?php if ($isBusinessInfo) : ?>
                    <?php hesabfa_Html_output::card_start(__('Business information', 'hesabfa')); ?>
                    <?php
                    hesabfa_Html_output::stat_grid(array(
                        array(__('Business name:', 'hesabfa'), $businessInfo["businessName"]),
                        array(__('Plan:', 'hesabfa'), $businessInfo["plan"]),
                        array(__('Document credit:', 'hesabfa'), $businessInfo["credit"]),
                        array(__('Expiry date:', 'hesabfa'), $expireDateStr),
                    ));
                    hesabfa_Html_output::card_end();
                    ?>
                <?php else : ?>
                    <section class="hesabfa-card">
                        <?php if ($hasCredentials) : ?>
                            <h2 class="hesabfa-card-title"><?php esc_html_e('Business information unavailable', 'hesabfa'); ?></h2>
                            <p><?php esc_html_e('Check the business plan and API address. If the problem persists, ask your hosting provider to check access to Hesabfa.', 'hesabfa'); ?></p>
                        <?php else : ?>
                            <h2 class="hesabfa-card-title"><?php esc_html_e('Getting started', 'hesabfa'); ?></h2>
                            <ol>
                                <li><a href="https://www.hesabfa.com/" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Create a Hesabfa account or sign in.', 'hesabfa'); ?></a></li>
                                <li><?php esc_html_e('Choose your business and save its credentials here.', 'hesabfa'); ?></li>
                                <li><?php esc_html_e('Review product, invoice and payment settings before syncing.', 'hesabfa'); ?></li>
                            </ol>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>
                <section class="hesabfa-card hesabfa-shortcuts">
                    <h2 class="hesabfa-card-title"><?php esc_html_e('Product tools', 'hesabfa'); ?></h2>
                    <?php
                    $shortcuts = [
                        ['sync', 'hesabfa-option&tab=sync#hesabfa-comparison', __('Compare prices and stock', 'hesabfa')],
                        ['link', 'hesabfa-sync-products-manually', __('Link products manually', 'hesabfa')],
                        ['copy', 'hesabfa-duplicates', __('Duplicate products', 'hesabfa')],
                    ];
                    foreach ($shortcuts as [$icon, $page, $label]) : ?>
                        <a href="<?php echo esc_url(admin_url('admin.php?page=' . $page)); ?>">
                            <?php hesabfa_Admin_Display::icon($icon); ?>
                            <?php echo esc_html($label); ?>
                            <?php hesabfa_Admin_Display::icon('chevron'); ?>
                        </a>
                    <?php endforeach; ?>
                </section>
            </aside>
        </div>
        <p class="hesabfa-reminder">
            <?php hesabfa_Admin_Display::icon('info'); ?>
            <?php esc_html_e('Keep product and customer codes and invoice numbers unchanged in Hesabfa. The plugin uses them to match records.', 'hesabfa'); ?>
        </p>
        <?php
    }

	public static function hesabfa_api_setting_save_field() {
		$previous_key = get_option( 'hesabfa_account_api' );
		$ssbhesabf_setting_fields = self::hesabfa_api_setting_fields();
		$Html_output              = new hesabfa_Html_output();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- save_fields() checks the capability and nonce before saving or allowing webhook registration.
		if ( isset( $_POST['hesabfa_integration'] ) && $Html_output->save_fields( $ssbhesabf_setting_fields ) ) {
			if ( $previous_key !== get_option( 'hesabfa_account_api' ) ) {
				delete_option( 'hesabfa_webhook_full' );
				delete_transient( 'hesabfa_price_lists_cache' );
				wp_unschedule_hook( 'hesabfa_retry_webhook' );
				wp_unschedule_hook( 'hesabfa_continue_changes' );
				delete_option( 'hesabfa_last_webhook_received_at' );
				delete_option( 'hesabfa_last_webhook_arrival_at' );
				delete_option( 'hesabfa_last_fallback_run_at' );
				delete_option( 'hesabfa_webhook_rejections' );
				delete_option( 'hesabfa_failed_window' );
				delete_option( 'hesabfa_webhook_endpoint_migrated' );
				update_option( 'hesabfa_last_log_check_id', 0 );
				delete_option( 'hesabfa_empty_change_history' );
				delete_option( 'hesabfa_initial_change_cursor' );
			}
			self::hesabfa_set_webhook();
		}
	}

	private static function getResultParameter( string $name, $default = null ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Query parameters only supply text and flags for display.
		return isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] )
			? sanitize_text_field( wp_unslash( $_GET[ $name ] ) )
			: $default;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	public static function hesabfa_export_setting() {
		$productExportResult = self::getResultParameter( 'productExportResult' );
		$productImportResult = self::getResultParameter( 'productImportResult' );
		$error               = self::getResultParameter( 'error' );

		if ( ! is_null( $productExportResult ) && $productExportResult === 'true' ) {
			$processed = self::getResultParameter( 'processed' );
			if ( $processed == 0 ) {
				hesabfa_Html_output::notice( __( 'No products were exported, all products were exported or there are no products.', 'hesabfa' ) );
			} else {
				/* translators: %s: Number of products exported. */
				hesabfa_Html_output::notice( sprintf( __( 'Export products completed. %s products added/updated.', 'hesabfa' ), $processed ) );
			}
		}

		if ( ! is_null( $productImportResult ) && $productImportResult === 'true' ) {
			$processed = self::getResultParameter( 'processed' );
			if ( $processed == 0 ) {
				hesabfa_Html_output::notice( __( 'No products were imported, all products were imported or there are no products.', 'hesabfa' ) );
			} else {
				/* translators: %s: Number of products imported. */
				hesabfa_Html_output::notice( sprintf( __( 'Import products completed. %s products added/updated.', 'hesabfa' ), $processed ) );
			}
		} elseif ( $productImportResult === 'false' ) {
			hesabfa_Html_output::notice( __( 'Import products failed. Please check the log file.', 'hesabfa' ), 'error' );
		}

		$productOpeningQuantityExportResult = self::getResultParameter( 'productOpeningQuantityExportResult' );
		if ( ! is_null( $productOpeningQuantityExportResult ) && $productOpeningQuantityExportResult === 'true' ) {
			hesabfa_Html_output::notice( __( 'Export product opening quantity completed.', 'hesabfa' ) );
		} elseif ( ! is_null( $productOpeningQuantityExportResult ) && $productOpeningQuantityExportResult === 'false' ) {
			$shareholderError = self::getResultParameter( 'shareholderError' );
			$noProduct        = self::getResultParameter( 'noProduct' );
			if ( $shareholderError == 'true' ) {
				hesabfa_Html_output::notice( __( 'Export product opening quantity failed. No shareholder exists, please define a shareholder in Hesabfa.', 'hesabfa' ), 'error' );
			} elseif ( $noProduct == 'true' ) {
				hesabfa_Html_output::notice( __( 'No product available for exporting the opening quantity.', 'hesabfa' ), 'error' );
			} else {
				hesabfa_Html_output::notice( __( 'Export product opening quantity failed. Please check the log file.', 'hesabfa' ), 'error' );
			}
		}

		$customerExportResult = self::getResultParameter( 'customerExportResult' );

		if ( ! is_null( $customerExportResult ) && $customerExportResult === 'true' ) {
			$processed = self::getResultParameter( 'processed' );
			if ( $processed == 0 ) {
				hesabfa_Html_output::notice( __( 'No customers were exported, all customers were exported or there are no customers.', 'hesabfa' ) );
			} else {
				/* translators: %s: Number of customers exported. */
				hesabfa_Html_output::notice( sprintf( __( 'Export customers completed. %s customers added.', 'hesabfa' ), $processed ) );
			}
		} elseif ( ! is_null( $customerExportResult ) && $customerExportResult === 'false' ) {
			if ( ! is_null( $error ) && $error === '-1' ) {
				hesabfa_Html_output::notice( __( 'Export customers failed. Hesabfa already contains customers.', 'hesabfa' ), 'error' );
			} else {
				hesabfa_Html_output::notice( __( 'Export customers failed. Please check the log file.', 'hesabfa' ), 'error' );
			}
		}

		?>
        <div class="notice notice-info">
            <p class="hesabfa-p"><?php echo esc_html__( 'Export can take several minutes.', 'hesabfa' ) ?></p>
        </div>

		<div id="hesabfa-product-export-error" class="notice notice-error" role="alert" hidden><p></p></div>
		<?php
		hesabfa_Html_output::action_card(
			__( 'Export Products', 'hesabfa' ),
			'hesabfa_export_products',
			admin_url( 'admin.php?page=hesabfa-option&tab=export' ),
			'hesabfa-export-product-submit',
			__( 'Export Products', 'hesabfa' ),
			__( 'Export and add all online store products to Hesabfa', 'hesabfa' ),
			'exportProducts',
			array(
				__( 'Unlinked products from the store are imported into Hesabfa.', 'hesabfa' ),
				__( 'If a product already exists both in the store and in Hesabfa but isn\'t linked, use the manual product sync option instead.', 'hesabfa' ),
				__( 'This operation does not import product quantity into Hesabfa; use the export opening quantity option for that.', 'hesabfa' ),
			)
		);

		hesabfa_Html_output::action_card(
			__( 'Export Products Opening Quantity', 'hesabfa' ),
			'hesabfa_export_products_opening_quantity',
			admin_url( 'admin.php?page=hesabfa-option&tab=export' ),
			'hesabfa-export-product-opening-quantity-submit',
			__( 'Export Products opening quantity', 'hesabfa' ),
			__( 'Export the products quantity and record the \'products opening quantity\' in the Hesabfa', 'hesabfa' ),
			'exportProductsOpeningQuantity',
			array(
				__( 'The current quantity of products in the store is recorded as the products\' opening quantity in Hesabfa.', 'hesabfa' ),
				__( 'Products with a zero price will not be added to the opening balance by this operation.', 'hesabfa' ),
				__( 'In general, use this option only once, after products have been exported to Hesabfa or after all products have been manually synced.', 'hesabfa' ),
			),
			'',
			get_option( 'hesabfa_use_export_product_opening_quantity' ) == true
		);

		hesabfa_Html_output::action_card(
			__( 'Export Customers', 'hesabfa' ),
			'hesabfa_export_customers',
			admin_url( 'admin.php?page=hesabfa-option&tab=export' ),
			'hesabfa-export-customer-submit',
			__( 'Export Customers', 'hesabfa' ),
			__( 'Export and add all online store customers to Hesabfa.', 'hesabfa' ),
			'exportCustomers',
			array(
				__( 'Unlinked customers from the store are imported into Hesabfa.', 'hesabfa' ),
				__( 'If a customer has been imported into Hesabfa more than once, you can use the merge transactions option in Hesabfa.', 'hesabfa' ),
			)
		);

		hesabfa_Html_output::action_card(
			__( 'Import Products', 'hesabfa' ),
			'hesabfa_import_products',
			admin_url( 'admin.php?page=hesabfa-option&tab=export' ),
			'hesabfa-import-product-submit',
			__( 'Import Products', 'hesabfa' ),
			__( 'Import and add all products from Hesabfa to online store', 'hesabfa' ),
			'importProducts',
			array(
				__( 'Unlinked products from Hesabfa are imported into the store.', 'hesabfa' ),
				__( 'If a product already exists both in the store and in Hesabfa but isn\'t linked, use the manual product sync option instead.', 'hesabfa' ),
				__( 'Products are imported with private status; you can change their status to published whenever you like.', 'hesabfa' ),
				__( 'All products are imported as simple products (not variable products).', 'hesabfa' ),
				__( 'Items that are inactive in Hesabfa are skipped unless this is turned off in the Catalog tab.', 'hesabfa' ),
			)
		);

		hesabfa_Html_output::card_start( __( 'Remove Hesabfa links', 'hesabfa' ) );
		?>
			<p class="hesabfa-p mt-0"><?php echo esc_html__( 'Remove the saved link between store records (orders, customers or products) and their matching Hesabfa records, without deleting the records themselves or anything in Hesabfa.', 'hesabfa' ); ?></p>
			<table class="form-table hesabfa-p">
				<tr style="vertical-align: top">
					<th scope="row" class="titledesc">
						<label for="hesabfa-remove-links-type"><?php echo esc_html__( 'Object type', 'hesabfa' ); ?></label>
					</th>
					<td class="forminp">
						<select id="hesabfa-remove-links-type" class="input-select">
							<option value="order"><?php echo esc_html__( 'Orders', 'hesabfa' ); ?></option>
							<option value="customer"><?php echo esc_html__( 'Customers', 'hesabfa' ); ?></option>
							<option value="product"><?php echo esc_html__( 'Products', 'hesabfa' ); ?></option>
						</select>
					</td>
				</tr>
				<tr style="vertical-align: top">
					<th scope="row" class="titledesc"><?php echo esc_html__( 'Range', 'hesabfa' ); ?></th>
					<td class="forminp">
						<fieldset>
							<label>
								<input type="radio" name="hesabfa-remove-links-mode" value="all" checked="checked"/>
								<?php echo esc_html__( 'Remove all links', 'hesabfa' ); ?>
							</label>
							<br/>
							<label>
								<input type="radio" name="hesabfa-remove-links-mode" value="range"/>
								<?php echo esc_html__( 'Remove links between two WooCommerce IDs', 'hesabfa' ); ?>
							</label>
							<div id="hesabfa-remove-links-range" style="display:none;margin-top:8px;">
								<input type="number" min="1" id="hesabfa-remove-links-from" class="input-text" style="width:120px !important;display:inline-block !important;" placeholder="<?php echo esc_attr__( 'From ID', 'hesabfa' ); ?>"/>
								<?php echo esc_html__( 'to', 'hesabfa' ); ?>
								<input type="number" min="1" id="hesabfa-remove-links-to" class="input-text" style="width:120px !important;display:inline-block !important;" placeholder="<?php echo esc_attr__( 'To ID', 'hesabfa' ); ?>"/>
							</div>
						</fieldset>
					</td>
				</tr>
			</table>
			<a href="javascript:void(0);" class="button hesabfa-btn-danger" id="hesabfa-remove-links-submit"><?php echo esc_html__( 'Remove links', 'hesabfa' ); ?></a>
			<p class="hesabfa-p mt-2 mb-0"><?php echo esc_html__( 'This only removes the saved Hesabfa code from the selected WooCommerce records; it does not delete anything in Hesabfa or in the store.', 'hesabfa' ); ?></p>
		<?php
		hesabfa_Html_output::card_end();
	}

	public static function hesabfa_sync_setting() {
		$result               = self::getProductsCount();
		$storeProductsCount   = $result["storeProductsCount"];
		$storeSimpleProductsCount   = $result["storeSimpleProductsCount"];
		$storeProductsVariationCount   = $result["storeProductsVariationCount"];
		$hesabfaProductsCount = $result["hesabfaProductsCount"];
		$linkedProductsCount  = $result["linkedProductsCount"];

		$changesSyncResult = self::getResultParameter( 'changesSyncResult', false );
		if ( ! is_null( $changesSyncResult ) && $changesSyncResult == 'true' ) {
			hesabfa_Html_output::notice( __( 'Sync completed, all Hesabfa changes synced successfully.', 'hesabfa' ) );
		}

		if ( 'false' === $changesSyncResult ) {
			hesabfa_Html_output::notice( __( 'Sync products failed. Please check the log file.', 'hesabfa' ), 'error' );
		}
		$productSyncResult = self::getResultParameter( 'productSyncResult' );
		if ( ! is_null( $productSyncResult ) && $productSyncResult == 'true' ) {
			hesabfa_Html_output::notice( __( 'Sync completed, all products price/quantity synced successfully.', 'hesabfa' ) );
		} elseif ( 'false' === $productSyncResult ) {
			hesabfa_Html_output::notice( __( 'Sync products failed. Please check the log file.', 'hesabfa' ), 'error' );
		}

		$orderSyncResult = self::getResultParameter( 'orderSyncResult' );

		if ( ! is_null( $orderSyncResult ) && $orderSyncResult === 'true' ) {
			$processed = self::getResultParameter( 'processed' );
			/* translators: %s: Number of orders synced. */
			hesabfa_Html_output::notice( sprintf( __( 'Order sync completed. %s order added.', 'hesabfa' ), $processed ) );
		} elseif ( ! is_null( $orderSyncResult ) && $orderSyncResult === 'false' ) {
			$fiscal = self::getResultParameter( 'fiscal', false );

			if ( $fiscal === 'true' ) {
				hesabfa_Html_output::notice( __( 'The date entered is not within the fiscal year.', 'hesabfa' ), 'error' );
			} else {
				hesabfa_Html_output::notice( __( 'Cannot sync orders. Please enter a valid date format.', 'hesabfa' ), 'error' );
			}
		}

		$productUpdateResult = self::getResultParameter( 'productUpdateResult', '' );
		if ( 'true' === $productUpdateResult ) {
			hesabfa_Html_output::notice( __( 'Update completed successfully.', 'hesabfa' ) );
		} elseif ( 'false' === $productUpdateResult ) {
			hesabfa_Html_output::notice( __( 'Update failed. Please check the log file.', 'hesabfa' ), 'error' );
		}
		?>

		<?php hesabfa_Html_output::card_start( __( 'Sync overview', 'hesabfa' ) ); ?>
            <?php
				hesabfa_Html_output::stat_grid( array(
					array( __( 'Number of products in store:', 'hesabfa' ), $storeProductsCount ),
					array( __( 'Number of simple products in store:', 'hesabfa' ), $storeSimpleProductsCount ),
					array( __( 'Number of products variations in store:', 'hesabfa' ), $storeProductsVariationCount ),
					array( __( 'Number of products in hesabfa:', 'hesabfa' ), $hesabfaProductsCount ),
					array( __( 'Number of linked products:', 'hesabfa' ), $linkedProductsCount ),
				) );
			?>
		<?php hesabfa_Html_output::card_end(); ?>

        <?php require __DIR__ . '/hesabfa-product-comparison.php'; ?>
        <div class="notice notice-info">
            <p class="hesabfa-p"><?php echo esc_html__( 'Sync can take several minutes.', 'hesabfa' ) ?></p>
        </div>

		<?php
		hesabfa_Html_output::action_card(
			__( 'Sync Products Quantity and Price', 'hesabfa' ),
			'hesabfa_sync_products',
			admin_url( 'admin.php?page=hesabfa-option&tab=sync' ),
			'hesabfa-sync-products-submit',
			__( 'Sync Products Quantity and Price', 'hesabfa' ),
			__( 'Sync quantity and price of products in hesabfa with online store.', 'hesabfa' ),
			'syncProducts',
			array(
				__( 'The quantity and price of products in the store are set based on their quantity and price in Hesabfa.', 'hesabfa' ),
				__( 'This operation follows the settings made in the Catalog tab.', 'hesabfa' ),
			),
			'',
			get_option( 'hesabfa_item_update_price' ) == 'no' && get_option( 'hesabfa_item_update_quantity' ) == 'no'
		);

		hesabfa_Html_output::action_card(
			__( 'Sync Orders', 'hesabfa' ),
			'hesabfa_sync_orders',
			admin_url( 'admin.php?page=hesabfa-option&tab=sync' ),
			'hesabfa-sync-orders-submit',
			__( 'Sync Orders', 'hesabfa' ),
			__( 'Sync/Add orders in online store with hesabfa from above date.', 'hesabfa' ),
			'syncOrders',
			array(
				__( 'Store orders not yet registered in Hesabfa from the selected date onward will be checked and registered in Hesabfa.', 'hesabfa' ),
				__( 'Note that this sync normally happens automatically once the plugin is activated and the API settings are complete; this option is only for cases where, for technical reasons such as a connection issue with Hesabfa or a bug, the sync did not happen.', 'hesabfa' ),
			),
			'<input type="date" aria-label="' . esc_attr__( 'Start date', 'hesabfa' ) . '" id="hesabfa_sync_order_date" name="hesabfa_sync_order_date" value="" class="datepicker"/> '
				. esc_html__( 'to', 'hesabfa' ) .
				' <input type="date" aria-label="' . esc_attr__( 'End date', 'hesabfa' ) . '" id="hesabfa_sync_order_end_date" name="hesabfa_sync_order_end_date" value="" class="datepicker"/> ',
			false,
			'<div id="syncOrdersStatistics"></div>'
		);

		hesabfa_Html_output::action_card(
			__( 'Update Products in Hesabfa based on store', 'hesabfa' ),
			'hesabfa_update_products',
			admin_url( 'admin.php?page=hesabfa-option&tab=sync' ),
			'hesabfa-update-products-submit',
			__( 'Update Products in Hesabfa based on store', 'hesabfa' ),
			__( 'Update products in hesabfa based on products definition in store.', 'hesabfa' ),
			'updateProducts',
			array(
				__( 'Product attributes such as name and price in Hesabfa are updated based on the store.', 'hesabfa' ),
				__( 'This operation does not change or update product quantity in Hesabfa.', 'hesabfa' ),
			)
		);
		?>
		<?php
	}

	public static function getProductsCount() {
        $func = new hesabfa_Admin_Functions();

		$storeProductsCount   = self::getProductCountsInStore();
		$storeSimpleProductsCount   = self::getSimpleProductCountsInStore();
		$storeProductsVariationCount   = self::getProductVariationCountsInStore();
		$hesabfaProductsCount = self::getProductCountsInHesabfa();
        $linkedProductsCount = $func->getLinkedProductsCount();

		return array(
			"storeProductsCount"            => $storeProductsCount,
			"storeSimpleProductsCount"      => $storeSimpleProductsCount,
			"storeProductsVariationCount"   => $storeProductsVariationCount,
			"hesabfaProductsCount"          => $hesabfaProductsCount,
			"linkedProductsCount"           => $linkedProductsCount
		);
	}

	public static function getProductCountsInHesabfa() {
		$hesabfa = new hesabfa_Api();

		$filters = array( array( "Property" => "ItemType", "Operator" => "=", "Value" => 0 ) );

		$response = $hesabfa->itemGetItems( array( 'Take' => 1, 'Filters' => $filters ) );
		if ( $response->Success ) {
			return (int) ( $response->Result->FilteredCount ?? 0 );
		} else {
			return 0;
		}
	}

    private static function storeProductCounts(): array {
        global $wpdb;
        $changed = wp_cache_get_last_changed('posts');
        $cached = wp_cache_get('product_counts', 'hesabfa');
        if (is_array($cached) && $cached['changed'] === $changed) {
            return $cached;
        }

        // A single aggregate counts a variable parent once, regardless of its number of children.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Count parents with children and total rows in one cached aggregate.
        $row = $wpdb->get_row(
            "SELECT COUNT(*) AS total,
                    COUNT(CASE WHEN p.post_type = 'product' THEN 1 END) AS parents,
                    SUM(CASE WHEN p.post_type = 'product' AND EXISTS (
                        SELECT 1 FROM {$wpdb->posts} v
                        WHERE v.post_parent = p.ID AND v.post_type = 'product_variation'
                    ) THEN 1 ELSE 0 END) AS variable_parents
             FROM {$wpdb->posts} p
             WHERE p.post_type IN ('product', 'product_variation')
               AND p.post_status IN ('publish', 'private', 'draft')"
        );
        $counts = [
            'changed' => $changed,
            'total' => (int) ($row->total ?? 0),
            'variable' => (int) ($row->variable_parents ?? 0),
            'simple' => (int) ($row->parents ?? 0) - (int) ($row->variable_parents ?? 0),
        ];
        if ($row && !$wpdb->last_error) {
            wp_cache_set('product_counts', $counts, 'hesabfa', 60);
        }
        return $counts;
    }

    public static function getProductCountsInStore() {
        return self::storeProductCounts()['total'];
    }

    public static function getSimpleProductCountsInStore() {
        return self::storeProductCounts()['simple'];
    }

    public static function getProductVariationCountsInStore() {
        return self::storeProductCounts()['variable'];
    }

	public static function getSubscriptionInfo() {
		static $cache = null;
		if ( $cache !== null ) {
			return $cache;
		}
		return $cache = self::getSubscriptionInfo_uncached();
	}

	private static function getSubscriptionInfo_uncached() {
		$businessName = '';
		$credit       = '';
		$expireDate   = '';
		$plan         = '';

		$hesabfa  = new hesabfa_Api();
		$response = $hesabfa->settingGetSubscriptionInfo();
		if ( ! empty( $response->Success ) && is_object( $response->Result ) ) {
			$businessName = $response->Result->Name ?? '';
			$credit       = $response->Result->Credit ?? '';
			$expireDate   = $response->Result->ExpireDate ?? '';
			$plan         = $response->Result->Subscription ?? '';
		}

		return array(
			"businessName" => $businessName,
			"credit"       => $credit,
			"expireDate"   => $expireDate,
			"plan"         => $plan
		);
	}

	public static function register_webhook() {
		update_option( 'hesabfa_webhook_retry_at', time() + HOUR_IN_SECONDS );
		require_once plugin_dir_path( dirname( __DIR__ ) ) . 'includes/class-hesabfa-webhook.php';
		$token = hesabfa_Webhook::getToken();
		$url   = add_query_arg( 'token', $token, rest_url( 'hesabfa/v1/webhook' ) );

		$hooks = self::read_webhook_slots();
		if ( null === $hooks ) {
			return null;
		}
		$hookIndex = self::choose_webhook_slot( $hooks, $url );
		if ( $hookIndex === false ) {
			delete_option( 'hesabfa_webhook_index' );
			update_option( 'hesabfa_webhook_full', 1 );
			return false;
		}
		return self::write_webhook_slot( $url, $hookIndex );
	}

	private static function write_webhook_slot( $url, $hookIndex, $verify = false ) {
		$password = get_option( 'hesabfa_webhook_password' );
		if ( ! is_string( $password ) || '' === $password ) {
			$password = wp_generate_password( 32, false, false );
			if ( ! update_option( 'hesabfa_webhook_password', $password, false ) ) {
				return null;
			}
		}
		$response = self::$hesabfaApi->settingSetChangeHook( $url, $password, $hookIndex );
		if ( ! is_object( $response ) || ! isset( $response->Success ) ) {
			return null;
		}

		if ( $response->Success ) {
			if ( $verify ) {
				$after = self::read_webhook_slots();
				if ( ( $after[ $hookIndex ] ?? '' ) !== $url ) {
					return null;
				}
			}
			delete_option( 'hesabfa_webhook_released' );
			update_option( 'hesabfa_webhook_index', $hookIndex );
			update_option( 'hesabfa_webhook_endpoint_migrated', 1 );
			delete_option( 'hesabfa_webhook_full' );
			delete_option( 'hesabfa_webhook_retry_at' );
		}

		return $response;
	}

	public static function hesabfa_set_webhook() {
		delete_option( 'hesabfa_webhook_released' );
		return self::validate_webhook_connection( self::register_webhook() );
	}

	private static function validate_webhook_connection( $response ) {

		$full = false === $response;

		if ( $response === null ) {
			update_option( 'hesabfa_live_mode', 0 );
			hesabfa_Html_output::notice( __( 'Cannot set Hesabfa webHook.', 'hesabfa' ), 'error' );
			return null;
		}

		if ( $full || is_object( $response ) ) {
			if ( $full || $response->Success ) {
				update_option( 'hesabfa_live_mode', 1 );
				update_option( 'hesabfa_business_expired', 0 );

				$historyReady = true;
				if ( (int) get_option( 'hesabfa_last_log_check_id' ) <= 0 && ! get_option( 'hesabfa_empty_change_history' ) ) {
					$pending = false;
					$latestChangeId = self::$hesabfaApi->initialChangeId( $pending );
					$historyReady = $latestChangeId !== null;
					if ( $latestChangeId !== null ) {
						update_option( 'hesabfa_last_log_check_id', $latestChangeId );
						update_option( 'hesabfa_empty_change_history', 0 === $latestChangeId );
						delete_option( 'hesabfa_initial_change_cursor' );
					} elseif ( $pending ) {
						hesabfa_Html_output::notice( __( 'The initial history scan will resume on the next periodic sync.', 'hesabfa' ), 'warning' );
					} else {
						hesabfa_Html_output::notice( __( 'Cannot check the last change ID.', 'hesabfa' ), 'error' );
					}
				}

				if ( self::$hesabfaAdminFunctions->isDateInFiscalYear( current_time( 'mysql' ) ) === 0 ) {
					hesabfa_Html_output::notice( __( 'The fiscal year has passed or not arrived. Please check the fiscal year settings in Hesabfa.', 'hesabfa' ), 'error' );
					update_option( 'hesabfa_live_mode', 0 );
				}

				$default_currency = self::$hesabfaApi->settingGetCurrency();
				if ( $default_currency->Success && is_string( $default_currency->Result->Currency ?? null ) ) {
					$woocommerce_currency = get_woocommerce_currency();
					$hesabfa_currency     = $default_currency->Result->Currency;
					if ( $hesabfa_currency == $woocommerce_currency || ( $hesabfa_currency == 'IRR' && $woocommerce_currency == 'IRT' ) || ( $hesabfa_currency == 'IRT' && $woocommerce_currency == 'IRR' ) ) {
						update_option( 'hesabfa_hesabfa_default_currency', $hesabfa_currency );
					} else {
						update_option( 'hesabfa_hesabfa_default_currency', 0 );
						update_option( 'hesabfa_live_mode', 0 );

						hesabfa_Html_output::notice( __( 'Hesabfa and WooCommerce default currency must be same.', 'hesabfa' ), 'error' );
					}
				} else {
					hesabfa_Html_output::notice( __( 'Cannot check the Hesabfa default currency.', 'hesabfa' ) . ' ' . $default_currency->ErrorMessage, 'error' );

					hesabfaLogService::log( array( "Cannot check the Hesabfa default currency. Error Message: $default_currency->ErrorMessage. Error Code: $default_currency->ErrorCode" ) );
				}

				if ( ! $full && $historyReady && get_option( 'hesabfa_live_mode' ) ) {
					hesabfa_Html_output::notice( __( 'API Setting updated. Test Successfully', 'hesabfa' ) );
				}
			} else {
				update_option( 'hesabfa_live_mode', 0 );

				if ( $response->ErrorCode === 108 ) {
					hesabfa_Html_output::notice( __( 'Cannot connect to Hesabfa. Business expired.', 'hesabfa' ) . ' ' . $response->ErrorMessage, 'error' );
					update_option( 'hesabfa_business_expired', 1 );
				} else {
					hesabfa_Html_output::notice( __( 'Cannot set Hesabfa webHook.', 'hesabfa' ) . ' ' . $response->ErrorMessage, 'error' );
					update_option( 'hesabfa_business_expired', 0 );
				}

				hesabfaLogService::log( array("Cannot set Hesabfa webHook. Error Message: $response->ErrorMessage. Error Code: $response->ErrorCode") );
			}
		} else {
			update_option( 'hesabfa_live_mode', 0 );

			hesabfa_Html_output::notice( __( 'Cannot connect to Hesabfa servers. Please check your Internet connection', 'hesabfa' ), 'error' );

			hesabfaLogService::log( array("Cannot connect to hesabfa servers. Check your internet connection" ) );
		}

		return $response;
	}

	private static function slot_snapshot( $hooks ) {
		return wp_hash( wp_json_encode( array( get_option( 'hesabfa_account_api' ), get_option( 'hesabfa_api_address' ), $hooks ) ) );
	}

	public static function hesabfa_home_setting_save_field() {
		if ( ! isset( $_POST['hesabfa_release_slot'] ) && ! isset( $_POST['hesabfa_replace_slot'] ) ) {
			self::hesabfa_api_setting_save_field();
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) || ! get_option( 'hesabfa_account_api' ) ) {
			return;
		}
		check_admin_referer( 'hesabfa_release_slot', 'hesabfa_slot_nonce' );
		$index = isset( $_POST['hesabfa_slot'] ) && is_string( $_POST['hesabfa_slot'] ) ? sanitize_text_field( wp_unslash( $_POST['hesabfa_slot'] ) ) : '';
		$snapshot = isset( $_POST['hesabfa_snapshot'] ) && is_string( $_POST['hesabfa_snapshot'] ) ? sanitize_text_field( wp_unslash( $_POST['hesabfa_snapshot'] ) ) : '';
		if ( ! in_array( $index, array( '1', '2', '3' ), true ) || ! isset( $_POST['hesabfa_confirm_release'] ) || '1' !== $_POST['hesabfa_confirm_release'] ) {
			hesabfa_Html_output::notice( __( 'Select a webhook and confirm disconnection.', 'hesabfa' ), 'error' );
			return;
		}
		$index = (int) $index;
		$hooks = self::read_webhook_slots();
		if ( empty( $hooks[ $index ] ) || ! hash_equals( self::slot_snapshot( $hooks ), $snapshot ) ) {
			hesabfa_Html_output::notice( __( 'The webhook list changed or could not be read. Review it and select again.', 'hesabfa' ), 'error' );
			return;
		}

		if ( isset( $_POST['hesabfa_replace_slot'] ) ) {
			require_once plugin_dir_path( dirname( __DIR__ ) ) . 'includes/class-hesabfa-webhook.php';
			$url = add_query_arg( 'token', hesabfa_Webhook::getToken(), rest_url( 'hesabfa/v1/webhook' ) );
			$result = self::write_webhook_slot( $url, $index, true );
			if ( empty( $result->Success ) ) {
				hesabfa_Html_output::notice( __( 'Could not verify the new destination. Check the webhook list before retrying.', 'hesabfa' ), 'error' );
				return;
			}
			/* translators: %d: webhook slot number. */
			hesabfa_Html_output::notice( sprintf( __( 'This store is now registered in slot %d.', 'hesabfa' ), $index ) );
			self::validate_webhook_connection( $result );
			return;
		}

		$result = self::$hesabfaApi->settingSetChangeHook( '', '', $index );
		$after = self::read_webhook_slots();
		if ( null === $after || '' !== ( $after[ $index ] ?? '' ) ) {
			hesabfa_Html_output::notice( empty( $result->Success )
				? __( 'Hesabfa did not confirm the empty URL. Check the webhook list.', 'hesabfa' )
				: __( 'The slot could not be verified as free. Refresh the list.', 'hesabfa' ), 'error' );
			return;
		}

		update_option( 'hesabfa_webhook_released', 1 );
		delete_option( 'hesabfa_webhook_full' );
		delete_option( 'hesabfa_webhook_retry_at' );
		if ( (int) get_option( 'hesabfa_webhook_index' ) === $index ) {
			delete_option( 'hesabfa_webhook_index' );
			delete_option( 'hesabfa_last_webhook_received_at' );
			delete_option( 'hesabfa_last_webhook_arrival_at' );
		}
		/* translators: %d: webhook slot number. */
		hesabfa_Html_output::notice( sprintf( __( 'Slot %d is free. Save the API settings to register this store.', 'hesabfa' ), $index ) );
	}

	private static function webhook_slots_card() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! get_option( 'hesabfa_account_api' ) ) {
			return;
		}
		$hooks = self::read_webhook_slots();
		hesabfa_Html_output::card_start( __( 'Business webhooks', 'hesabfa' ) );
		if ( null === $hooks ) {
			hesabfa_Html_output::notice( __( 'Could not load webhooks. Refresh this page to try again.', 'hesabfa' ), 'error' );
			hesabfa_Html_output::card_end();
			return;
		}
		$token = get_option( 'hesabfa_webhook_token', '' );
		$currentUrl = add_query_arg( 'token', $token, rest_url( 'hesabfa/v1/webhook' ) );
		?>
		<form method="post">
			<?php wp_nonce_field( 'hesabfa_release_slot', 'hesabfa_slot_nonce' ); ?>
			<input type="hidden" name="hesabfa_snapshot" value="<?php echo esc_attr( self::slot_snapshot( $hooks ) ); ?>">
			<table class="widefat striped hesabfa-hooks">
				<thead><tr>
					<th><?php esc_html_e( 'Slot', 'hesabfa' ); ?></th>
					<th><?php esc_html_e( 'Destination (routing details only)', 'hesabfa' ); ?></th>
					<th><?php esc_html_e( 'Status', 'hesabfa' ); ?></th>
				</tr></thead>
				<tbody>
				<?php for ( $i = 1; $i <= 3; $i++ ) :
					$address = $hooks[ $i ] ?? '';
					$free = '' === $address;
					$parts = wp_parse_url( $address );
					$display = empty( $parts['host'] ) ? '—' : $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( $parts['path'] ?? '' );

					wp_parse_str( $parts['query'] ?? '', $route_args );
					if ( '1' === ( $route_args['ssbhesabfa_webhook'] ?? '' ) ) {
						$display .= '?ssbhesabfa_webhook=1';
					} elseif ( '1' === ( $route_args['hesabfa_webhook'] ?? '' ) ) {
						$display .= '?hesabfa_webhook=1';
					} elseif ( '/hesabfa/v1/webhook' === ( $route_args['rest_route'] ?? '' ) ) {
						$display .= '?rest_route=/hesabfa/v1/webhook';
					}
					$own = ! empty( $token ) && $address === $currentUrl;
					$state = $free ? __( 'Free', 'hesabfa' ) : __( 'In use', 'hesabfa' );
					if ( $own ) {
						$state = __( 'This store', 'hesabfa' );
					} elseif ( ! $free && $i === self::choose_webhook_slot( array( $i => $address ), $currentUrl ) ) {
						$state = __( 'This store (outdated address)', 'hesabfa' );
					}
					?>
					<tr>
						<td><label><input type="radio" name="hesabfa_slot" value="<?php echo (int) $i; ?>" <?php disabled( $free ); ?> required> <?php echo (int) $i; ?></label></td>
						<td><bdi dir="ltr" style="overflow-wrap:anywhere"><?php echo esc_html( $display ); ?></bdi></td>
						<td><span class="hesabfa-hook-state <?php echo $own ? 'is-own' : ''; ?>"><?php echo esc_html( $state ); ?></span></td>
					</tr>
				<?php endfor; ?>
				</tbody>
			</table>
			<?php if ( array_filter( $hooks ) ) : ?>
				<p><label><input type="checkbox" name="hesabfa_confirm_release" value="1" required>
					<?php esc_html_e( 'I understand that the selected destination will stop receiving changes from Hesabfa.', 'hesabfa' ); ?>
				</label></p>
				<button class="button button-primary" type="submit" name="hesabfa_replace_slot" value="1"><?php esc_html_e( 'Replace selected destination with this store', 'hesabfa' ); ?></button>
				<button class="button hesabfa-btn-danger" type="submit" name="hesabfa_release_slot" value="1"><?php esc_html_e( 'Release selected slot', 'hesabfa' ); ?></button>
			<?php endif; ?>
		</form>
		<?php
		hesabfa_Html_output::card_end();
	}

	public static function webhook_destination_status( $url ) {
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return 'https_required';
		}
		$hooks = self::read_webhook_slots();
		if ( null === $hooks ) {
			return 'unavailable';
		}
		if ( in_array( $url, $hooks, true ) ) {
			return 'matched';
		}
		return false === self::choose_webhook_slot( $hooks, $url ) ? 'full' : 'mismatch';
	}

	private static function read_webhook_slots() {
		$response = self::$hesabfaApi->settingGetChangeHook();
		if ( ! is_object( $response ) || empty( $response->Success ) ) {
			hesabfaLogService::writeLogStr( 'GetChangeHook failed. Code: ' . hesabfa_Api::diagnosticCode( $response ) );

			return null;
		}

		$hooks = array();
		if ( ! isset( $response->Result ) || ! is_array( $response->Result ) ) {
			hesabfaLogService::writeLogStr( 'GetChangeHook failed. Invalid destination list.' );
			return null;
		}
		foreach ( $response->Result as $hook ) {
			$hook  = (array) $hook;
			$index = $hook['index'] ?? $hook['Index'] ?? null;
			$address = $hook['url'] ?? $hook['Url'] ?? $hook['URL'] ?? null;
			if ( null === $address && array_intersect( array_keys( $hook ), array( 'url', 'Url', 'URL' ) ) ) {
				$address = '';
			}
			if ( ! in_array( $index, array( 1, 2, 3, '1', '2', '3' ), true ) || isset( $hooks[ $index ] ) || ! is_string( $address ) ) {
				hesabfaLogService::writeLogStr( 'GetChangeHook failed. Invalid or duplicate slot.' );
				return null;
			}
			$hooks[ $index ] = trim( $address );
		}

		ksort( $hooks );
		return $hooks;
	}

	private static function choose_webhook_slot( $hooks, $url ) {
		$normalize = static function ( $hookUrl ) {
			$parts = wp_parse_url( trim( (string) $hookUrl ) );
			if ( empty( $parts['host'] ) ) {
				return null;
			}
			wp_parse_str( $parts['query'] ?? '', $query );
			unset( $query['token'] );
			ksort( $query );

			return array(
				strtolower( $parts['host'] ),
				$parts['port'] ?? null,
				rtrim( $parts['path'] ?? '', '/' ),
				$query,
			);
		};

		$routes = array(
			$url,
			home_url( '/' . rest_get_url_prefix() . '/hesabfa/v1/webhook' ),
			home_url( '/index.php/' . rest_get_url_prefix() . '/hesabfa/v1/webhook' ),
			home_url( '/?rest_route=/hesabfa/v1/webhook' ),
			home_url( '/hesabfa-webhook.php' ),
			home_url( '/?hesabfa_webhook=1' ),
			home_url( '/index.php?hesabfa_webhook=1' ),

			get_site_url() . '/index.php?ssbhesabfa_webhook=1',
		);
		foreach ( $routes as $route ) {
			$endpoint = $normalize( $route );
			foreach ( $hooks as $index => $hookUrl ) {
				if ( null !== $endpoint && $normalize( $hookUrl ) === $endpoint ) {
					return $index;
				}
			}
		}

		for ( $index = 1; $index <= 3; $index ++ ) {
			if ( ! isset( $hooks[ $index ] ) || '' === $hooks[ $index ] ) {
				return $index;
			}
		}

		return false;
	}

	public static function hesabfa_get_banks(): array {
		static $cache = null;
		if ( $cache !== null ) {
			return $cache;
		}
		return $cache = self::hesabfa_get_banks_uncached();
	}

	private static function hesabfa_get_banks_uncached(): array {
		$banks = self::$hesabfaApi->settingGetBanks();
		if ( empty( $banks->Success ) || ! is_array( $banks->Result ?? null ) ) {
			hesabfa_Html_output::notice( __( 'Cannot get Banks detail.', 'hesabfa' ), 'error' );
			hesabfaLogService::writeLogStr( 'Cannot get banks. Code: ' . hesabfa_Api::diagnosticCode( $banks ) );
			return array();
		}
		return self::payment_account_options( $banks->Result, 'bank' );
	}

	public static function hesabfa_get_cashes(): array {
		static $cache = null;
		if ( $cache !== null ) {
			return $cache;
		}
		return $cache = self::hesabfa_get_cashes_uncached();
	}

	private static function hesabfa_get_cashes_uncached(): array {
		$cashes = self::$hesabfaApi->settingGetCashes();
		if ( empty( $cashes->Success ) || ! is_array( $cashes->Result ?? null ) ) {
			hesabfa_Html_output::notice( __( 'Could not load cash accounts from Hesabfa.', 'hesabfa' ), 'error' );
			hesabfaLogService::writeLogStr( 'Cannot get cash accounts. Code: ' . hesabfa_Api::diagnosticCode( $cashes ) );
			return array();
		}
		return self::payment_account_options( $cashes->Result, 'cash' );
	}

	private static function payment_account_options( array $accounts, string $type ): array {
		$currency   = get_woocommerce_currency();
		$currencies = in_array( $currency, array( 'IRR', 'IRT' ), true ) ? array( 'IRR', 'IRT' ) : array( $currency );
		$options    = array();
		foreach ( $accounts as $account ) {
			$code = $account->Code ?? null;
			if ( ! ( is_string( $code ) || is_int( $code ) ) || ! preg_match( '/^[0-9]+$/D', (string) $code )
				|| ! in_array( $account->Currency ?? null, $currencies, true ) ) {
				continue;
			}
			if ( 'cash' === $type ) {
				if ( ! is_string( $account->Name ?? null ) ) {
					continue;
				}
				$label = $account->Name;
			} else {
				$parts = array_filter( array( $account->Name ?? '', $account->Branch ?? '', $account->AccountNumber ?? '' ), 'is_scalar' );
				$label = implode( ' - ', array_filter( $parts, 'strlen' ) );
			}
			$options[ $type . $code ] = '' !== $label ? $label : (string) $code;
		}
		return $options;
	}

	public static function hesabfa_get_projects() {
		static $cache = null;
		if ( $cache !== null ) {
			return $cache;
		}
		return $cache = self::hesabfa_get_projects_uncached();
	}

	private static function hesabfa_get_projects_uncached() {
		$projects = self::$hesabfaApi->settingGetProjects();

		if ( ! empty( $projects->Success ) && is_array( $projects->Result ?? null ) ) {
			$available_projects        = array();
			$available_projects[ - 1 ] = __( 'Choose', 'hesabfa' );
			foreach ( $projects->Result as $project ) {
				if (!(!empty($project->Active) && is_string($project->Title ?? null))) continue;
				$available_projects[ $project->Title ] = $project->Title;
			}

			return $available_projects;
		} else {
			hesabfa_Html_output::notice( __( 'Cannot get Projects detail.', 'hesabfa' ), 'error' );
			hesabfaLogService::log( array("Cannot get projects information. Error Code:$projects->ErrorCode. Error Message: $projects->ErrorMessage.") );

			return array( '0' => __( 'Cannot get projects detail.', 'hesabfa' ) );
		}
	}

	public static function hesabfa_get_salesmen() {
		static $cache = null;
		if ( $cache !== null ) {
			return $cache;
		}
		return $cache = self::hesabfa_get_salesmen_uncached();
	}

	private static function hesabfa_get_salesmen_uncached() {
		$salesmen = self::$hesabfaApi->settingGetSalesmen();

		if ( ! empty( $salesmen->Success ) && is_array( $salesmen->Result ?? null ) ) {
			$available_salesmen        = array();
			$available_salesmen[ - 1 ] = __( 'Choose', 'hesabfa' );
			foreach ( $salesmen->Result as $salesman ) {
				if (!(!empty($salesman->Active) && is_scalar($salesman->Code ?? null) && is_string($salesman->Name ?? null))) continue;
				$available_salesmen[ $salesman->Code ] = $salesman->Name;
			}

			return $available_salesmen;
		} else {
			hesabfa_Html_output::notice( __( 'Cannot get Salesmen detail.', 'hesabfa' ), 'error' );
			hesabfaLogService::log( array("Cannot get salesmen information. Error Code: $salesmen->ErrorCode Error Message: .$salesmen->ErrorMessage.") );

			return array( '0' => __( 'Cannot get salesmen detail.', 'hesabfa' ) );
		}
	}

	public static function hesabfa_log_setting() {
		$cleanLogResult = self::getResultParameter( 'cleanLogResult' );

		if ( ! is_null( $cleanLogResult ) && $cleanLogResult === 'true' ) {
			hesabfa_Html_output::notice( __( 'The log file was cleared.', 'hesabfa' ) );
		} elseif ( $cleanLogResult === 'false' ) {
			hesabfa_Html_output::notice( __( 'Log file not found.', 'hesabfa' ), 'error' );
		}

		self::hesabfa_tab_log_html();
	}

    public static function hesabfa_tab_log_html()
    {
        self::hesabfa_log_handle_actions();

        $currentLogDate = self::hesabfa_get_current_log_date();
        $logFilePath    = hesabfaLogService::getLogFilePath( $currentLogDate );
        $downloadUrl    = wp_nonce_url(
            admin_url( 'admin-post.php?action=hesabfa_download_log&date=' . rawurlencode( $currentLogDate ) ),
            'hesabfa_download_log'
        );

        global $wpdb;

        $performanceStats = HesabfaPerformanceMonitor::getCurrentStats();
        $executionTimeMs  = $performanceStats['execution_time_ms'];
        $memoryMb         = $performanceStats['memory_mb'];
        $peakMemoryMb     = $performanceStats['peak_memory_mb'];

        ?>
        <div class="hesabfa-tab-content">

            <section class="hesabfa-card">
                <h1 class="hesabfa-tab-page-title"><?php esc_html_e('Events and bugs log', 'hesabfa'); ?></h1>
                <form method="post" class="hesabfa-log-toolbar">
                    <div class="hesabfa-log-field">
                        <label for="hesabfa_find_log_date"><?php esc_html_e('Date', 'hesabfa'); ?></label>
                        <input
                                type="date"
                                id="hesabfa_find_log_date"
                                name="hesabfa_find_log_date"
                                value="<?php echo esc_attr( $currentLogDate ); ?>"
                                class="datepicker"
                        />
                    </div>
                    <button
                            class="button button-primary hesabfa-f"
                            id="hesabfa-find-log-submit"
                            name="hesabfa-find-log-submit"
                    >
                        <?php echo esc_html__( 'Find Log File', 'hesabfa' ); ?>
                    </button>

                    <a
                            class="button button-secondary hesabfa-f"
                            target="_blank"
                            href="<?php echo esc_url( $downloadUrl ); ?>"
                    >
                        <?php echo esc_html__( 'Download log file', 'hesabfa' ); ?>
                    </a>
                </form>
                <?php self::ShowLogHistoryForm($currentLogDate); ?>
                <p class="description"><?php esc_html_e('The log history list only shows log files available for the last 10 days.', 'hesabfa'); ?></p>
                <?php
                if (
                    $logFilePath !== '' &&
                    file_exists($logFilePath) &&
                    (filesize($logFilePath) / 1000) > 1000
                ) {

                    $fileSizeInMb = round(
                        (filesize($logFilePath) / 1000) / 1000,
                        2
                    );

                    echo '<div class="notice notice-warning">';

                    echo '<p class="hesabfa-p">';

                    echo esc_html__(
                        'The log file size is large, clean log file.',
                        'hesabfa'
                    );

                    echo ' (' . esc_html($fileSizeInMb) . 'MB)';

                    echo '</p>';

                    echo '</div>';

                } else {

                    $logFileContent = hesabfaLogService::readLog($logFilePath);

                    self::ShowTableLog(
                        $logFileContent,
                        $currentLogDate
                    );
                }

                ?>

            </section>

            <details class="hesabfa-card hesabfa-tools">
                <summary><?php esc_html_e('Log retention and deletion', 'hesabfa'); ?></summary>
                <p><?php esc_html_e('Deleting all log files permanently removes every stored log.', 'hesabfa'); ?></p>
                <div class="hesabfa-log-toolbar">
                    <form method="post">
                        <?php wp_nonce_field( 'hesabfa_log_actions', 'hesabfa_log_nonce' ); ?>
                        <button
                                name="deleteLogFiles"
                                class="button hesabfa-btn-danger"
                                onclick="return confirm('<?php echo esc_js( __( 'This will permanently delete every stored log file. Continue?', 'hesabfa' ) ); ?>');"
                        >
                            <?php echo esc_html__( 'Delete All Log Files', 'hesabfa' ); ?>
                        </button>
                    </form>

                    <form method="post">
                        <?php wp_nonce_field( 'hesabfa_log_actions', 'hesabfa_log_nonce' ); ?>
                        <input
                                type="hidden"
                                name="currentLogFileDate"
                                value="<?php echo esc_attr( $currentLogDate ); ?>"
                        >

                        <button
                                class="button hesabfa-btn-danger"
                                onclick="return confirm('<?php echo esc_js(__('Delete this log file?', 'hesabfa')); ?>');"
                                id="hesabfa-log-clean-submit"
                                name="hesabfa-log-clean-submit"
                        >
                            <?php echo esc_html__( 'Clean current log', 'hesabfa' ); ?> <bdi><?php echo esc_html($currentLogDate); ?></bdi>
                        </button>
                    </form>

                </div>
                <form method="post" class="hesabfa-log-toolbar">
                    <?php wp_nonce_field( 'hesabfa_log_actions', 'hesabfa_log_nonce' ); ?>
                    <div class="hesabfa-log-field">
                        <label for="hesabfa_delete_log_date_from"><?php esc_html_e('From', 'hesabfa'); ?></label>
                        <input
                                type="date"
                                id="hesabfa_delete_log_date_from"
                                name="hesabfa_delete_log_date_from"
                                value=""
                                class="datepicker"
                        />

                    </div>
                    <div class="hesabfa-log-field">
                        <label for="hesabfa_delete_log_date_to"><?php esc_html_e('To', 'hesabfa'); ?></label>
                        <input
                                type="date"
                                id="hesabfa_delete_log_date_to"
                                name="hesabfa_delete_log_date_to"
                                value=""
                                class="datepicker"
                        />
                    </div>
                    <button
                            class="button hesabfa-btn-danger"
                            id="hesabfa-delete-logs-between-two-dates"
                            name="hesabfa-delete-logs-between-two-dates"
                            onclick="return confirm('<?php echo esc_js( __( 'This will permanently delete every log file in the selected date range. Continue?', 'hesabfa' ) ); ?>');"
                    >
                        <?php echo esc_html__( 'Delete Logs Between These Two Dates', 'hesabfa' ); ?>
                    </button>
                </form>
                <form method="post" class="hesabfa-log-toolbar">
                    <?php wp_nonce_field( 'hesabfa_log_actions', 'hesabfa_log_nonce' ); ?>
                    <div class="hesabfa-log-field">
                        <label for="hesabfa_auto_delete_logs_days">
                            <?php echo esc_html__( 'Automatically delete log files older than', 'hesabfa' ); ?>
                        </label>
                        <?php $autoDeleteLogsDays = (int) get_option( 'hesabfa_auto_delete_logs_days', 0 ); ?>
                        <select
                                id="hesabfa_auto_delete_logs_days"
                                name="hesabfa_auto_delete_logs_days"
                        >
                            <option value="0" <?php selected( $autoDeleteLogsDays, 0 ); ?>>
                                <?php echo esc_html__( 'Disabled', 'hesabfa' ); ?>
                            </option>
                            <option value="3" <?php selected( $autoDeleteLogsDays, 3 ); ?>>
                                <?php echo esc_html__( '3 days', 'hesabfa' ); ?>
                            </option>
                            <option value="5" <?php selected( $autoDeleteLogsDays, 5 ); ?>>
                                <?php echo esc_html__( '5 days', 'hesabfa' ); ?>
                            </option>
                            <option value="7" <?php selected( $autoDeleteLogsDays, 7 ); ?>>
                                <?php echo esc_html__( '7 days', 'hesabfa' ); ?>
                            </option>
                        </select>
                    </div>
                    <button
                            class="button button-primary hesabfa-f"
                            id="hesabfa-save-auto-delete-logs"
                            name="hesabfa-save-auto-delete-logs"
                    >
                        <?php echo esc_html__( 'Save', 'hesabfa' ); ?>
                    </button>
                </form>
            </details>

            <div class="hesabfa-card">
            <?php
            $lastRun = static function ( $option ) {
                $time = (int) get_option( $option );
                return $time > 0 ? wp_date( 'Y-m-d H:i:s', $time ) : __( 'Never', 'hesabfa' );
            };
            $fallback = get_option( 'hesabfa_webhook_fallback_sync', 'yes' ) === 'yes';
            $checkpoint = (int) get_option( 'hesabfa_last_log_check_id' );

            hesabfa_Html_output::stat_grid( array(
                array( __( 'Last authenticated webhook arrival', 'hesabfa' ), $lastRun( 'hesabfa_last_webhook_arrival_at' ) ),
                array( __( 'Last successful webhook processing', 'hesabfa' ), $lastRun( 'hesabfa_last_webhook_received_at' ) ),
                array( __( 'Last periodic sync attempt', 'hesabfa' ), $fallback ? $lastRun( 'hesabfa_last_fallback_run_at' ) : __( 'Disabled', 'hesabfa' ) ),
                array( __( 'Last change ID', 'hesabfa' ), $checkpoint || get_option( 'hesabfa_empty_change_history' ) ? (string) $checkpoint : '—' ),
            ) );
            if ( 'yes' !== get_option( 'hesabfa_item_update_quantity' ) ) {
                hesabfa_Html_output::notice( __( 'Automatic stock updates are disabled in product settings.', 'hesabfa' ), 'warning' );
            }
            ?>


                <button type="button" class="button button-primary" id="hesabfa-test-webhook">
                    <?php echo esc_html__( 'Test webhook delivery', 'hesabfa' ); ?>
                </button>
                <p class="hesabfa-p mb-0">
                    <?php echo esc_html__( "Tests the callback address from this server. To confirm delivery from Hesabfa, change a linked item in Hesabfa and check the last delivery time.", 'hesabfa' ); ?>
                </p>
                <div id="hesabfa-test-webhook-result" class="mt-2" role="status"></div>
            </div>

            <div class="hesabfa-card hesabfa-f mt-3">

                <label class="fw-bold mb-3 d-block">
                    <?php echo esc_html__( 'Performance', 'hesabfa' ); ?>
                </label>

                <div class="hesabfa-performance-grid">

                    <div class="hesabfa-performance-item">

                    <span class="hesabfa-performance-label">
                        <?php echo esc_html__( 'Execution Time', 'hesabfa' ); ?>
                    </span>

                        <strong>
                            <?php echo esc_html( $executionTimeMs ); ?> ms
                        </strong>

                    </div>

                    <div class="hesabfa-performance-item">

                    <span class="hesabfa-performance-label">
                        <?php echo esc_html__( 'Memory Usage', 'hesabfa' ); ?>
                    </span>

                        <strong>
                            <?php echo esc_html( $memoryMb ); ?> MB
                        </strong>

                    </div>

                    <div class="hesabfa-performance-item">

                    <span class="hesabfa-performance-label">
                        <?php echo esc_html__( 'Peak Memory', 'hesabfa' ); ?>
                    </span>

                        <strong>
                            <?php echo esc_html( $peakMemoryMb ); ?> MB
                        </strong>

                    </div>

                </div>

                <?php
                $performanceHistory = HesabfaPerformanceMonitor::getHistory();
                ?>

                <label class="fw-bold mb-2 mt-3 d-block">
                    <?php echo esc_html__( 'Recent Operations', 'hesabfa' ); ?>
                </label>

                <?php if ( empty( $performanceHistory ) ): ?>

                    <p class="hesabfa-p mb-0">
                        <?php echo esc_html__( 'No sync/export operations have been recorded yet. This list fills in as products, customers and orders are sent to Hesabfa.', 'hesabfa' ); ?>
                    </p>

                <?php else: ?>

                    <div class="table-wrapper" style="max-height: 320px;">
                        <table class="widefat striped">
                            <thead>
                            <tr>
                                <th scope="col"><?php echo esc_html__( 'Operation', 'hesabfa' ); ?></th>
                                <th scope="col"><?php echo esc_html__( 'Details', 'hesabfa' ); ?></th>
                                <th scope="col"><?php echo esc_html__( 'Time', 'hesabfa' ); ?></th>
                                <th scope="col"><?php echo esc_html__( 'Memory', 'hesabfa' ); ?></th>
                                <th scope="col"><?php echo esc_html__( 'When', 'hesabfa' ); ?></th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ( $performanceHistory as $entry ): ?>
                                <tr>
                                    <td><?php echo esc_html( $entry['name'] ?? '' ); ?></td>
                                    <td><?php echo esc_html( self::formatPerformanceContext( $entry ) ); ?></td>
                                    <td><?php echo esc_html( ( $entry['time_ms'] ?? 0 ) . ' ms' ); ?></td>
                                    <td><?php echo esc_html( ( $entry['memory_mb'] ?? 0 ) . ' MB' ); ?></td>
                                    <td><?php echo esc_html( $entry['time'] ?? '' ); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <form method="post" class="mt-2">
                        <?php wp_nonce_field( 'hesabfa_log_actions', 'hesabfa_log_nonce' ); ?>
                        <button
                                class="button hesabfa-btn-danger"
                                id="hesabfa-performance-clear-submit"
                                name="hesabfa-performance-clear-submit"
                        >
                            <?php echo esc_html__( 'Clear performance history', 'hesabfa' ); ?>
                        </button>
                    </form>

                <?php endif; ?>

            </div>

        </div>

        <?php
    }

	private static function hesabfa_log_handle_actions() {
		$actions = array( 'deleteLogFiles', 'hesabfa-log-clean-submit', 'hesabfa-save-auto-delete-logs', 'hesabfa-performance-clear-submit', 'hesabfa-delete-logs-between-two-dates' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only detect the action; the capability and nonce are checked before any log changes.
		$requested = array_values( array_intersect( $actions, array_keys( $_POST ) ) );
		if ( empty( $requested ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' )
			|| ! isset( $_POST['hesabfa_log_nonce'] ) || ! is_string( $_POST['hesabfa_log_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['hesabfa_log_nonce'] ) ), 'hesabfa_log_actions' ) ) {
			hesabfa_Html_output::notice( __( 'Security check failed', 'hesabfa' ), 'error' );
			return;
		}

		if ( isset( $_POST['deleteLogFiles'] ) ) {
			$deleted = hesabfaLogService::deleteAllLogs();
			hesabfaLogService::writeLogStr( "All log files deleted ($deleted)." );
		}

		if ( isset( $_POST['hesabfa-log-clean-submit'] ) ) {
			$date = isset( $_POST['currentLogFileDate'] ) && is_string( $_POST['currentLogFileDate'] ) ? sanitize_text_field( wp_unslash( $_POST['currentLogFileDate'] ) ) : hesabfaLogService::today();
			if ( hesabfaLogService::deleteLog( $date ) ) {
				hesabfaLogService::writeLogStr( "Selected Log File Deleted" );
			}
		}

		if ( isset( $_POST['hesabfa-save-auto-delete-logs'] ) ) {
			$days = isset( $_POST['hesabfa_auto_delete_logs_days'] ) && is_string( $_POST['hesabfa_auto_delete_logs_days'] ) ? (int) sanitize_text_field( wp_unslash( $_POST['hesabfa_auto_delete_logs_days'] ) ) : 0;
			if ( ! in_array( $days, array( 0, 3, 5, 7 ), true ) ) {
				$days = 0;
			}

			update_option( 'hesabfa_auto_delete_logs_days', $days );

			if ( $days > 0 ) {
				hesabfaLogService::writeLogStr( "Auto-delete log files setting saved: older than {$days} days." );
			} else {
				hesabfaLogService::writeLogStr( 'Auto-delete log files setting disabled.' );
			}
		}

		if ( isset( $_POST['hesabfa-performance-clear-submit'] ) ) {
			HesabfaPerformanceMonitor::clearHistory();
			hesabfaLogService::writeLogStr( "Performance history cleared" );
		}

		if ( isset( $_POST['hesabfa-delete-logs-between-two-dates'] ) ) {
			$startDate = isset( $_POST['hesabfa_delete_log_date_from'] ) && is_string( $_POST['hesabfa_delete_log_date_from'] ) ? sanitize_text_field( wp_unslash( $_POST['hesabfa_delete_log_date_from'] ) ) : '';
			$endDate   = isset( $_POST['hesabfa_delete_log_date_to'] ) && is_string( $_POST['hesabfa_delete_log_date_to'] ) ? sanitize_text_field( wp_unslash( $_POST['hesabfa_delete_log_date_to'] ) ) : '';
			$deleted   = hesabfaLogService::deleteLogsBetween( $startDate, $endDate );
			hesabfaLogService::writeLogStr( "Log files deleted between $startDate and $endDate ($deleted)." );
		}
	}

	public static function hesabfa_download_log() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'hesabfa' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'hesabfa_download_log' );

		$date = isset( $_GET['date'] ) && is_string( $_GET['date'] ) ? sanitize_text_field( wp_unslash( $_GET['date'] ) ) : '';
		$file = hesabfaLogService::getLogFilePath( $date );
		if ( $file === '' || ! is_file( $file ) || is_link( $file ) ) {
			wp_die( esc_html__( 'Log file not found.', 'hesabfa' ), '', array( 'response' => 404 ) );
		}

		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . basename( $file ) . '"' );
		header( 'Content-Length: ' . filesize( $file ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Stream the local attachment without loading the entire log into memory.
		readfile( $file );
		exit;
	}

	private static function formatPerformanceContext( array $entry ): string {
		$skip = array( 'name', 'time_ms', 'memory_mb', 'peak_memory_mb', 'time' );
		$parts = array();

		foreach ( $entry as $key => $value ) {
			if ( in_array( $key, $skip, true ) ) {
				continue;
			}
			if ( is_bool( $value ) ) {
				$value = $value ? __( 'yes', 'hesabfa' ) : __( 'no', 'hesabfa' );
			}
			$parts[] = $key . ': ' . $value;
		}

		return implode( ', ', $parts );
	}

	private static function hesabfa_get_current_log_date() {
		foreach ( array( 'changeLogFile', 'hesabfa_find_log_date' ) as $key ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- These fields only choose a date to display; access is controlled by the settings page capability.
			if ( isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) {
				$date = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
				if ( hesabfaLogService::isValidDate( $date ) ) {
					return $date;
				}
			}
			// phpcs:enable WordPress.Security.NonceVerification.Missing
		}

		return hesabfaLogService::today();
	}

	private static function hesabfa_parse_log_entries( $logFileContent ) {
		$entries = array();
		if ( empty( $logFileContent ) ) {
			return $entries;
		}

		$lines = explode( PHP_EOL, $logFileContent );
		foreach ( $lines as $line ) {
			if ( trim( $line ) === '' ) {
				continue;
			}
			if ( preg_match( '/^\[(.*?)\]\s*(.*?)\((.*?)\)\s*(.*)$/u', $line, $m ) ) {
				$entries[] = array(
					'date'    => $m[1],
					'user'    => $m[2],
					'email'   => $m[3],
					'message' => $m[4],
				);
			} elseif ( ! empty( $entries ) ) {
				$last = count( $entries ) - 1;
				$entries[ $last ]['message'] .= "\n" . $line;
			}
		}

		return array_reverse( $entries );
	}

	private static function hesabfa_log_severity_class( $message ) {
		$lower = mb_strtolower( $message );

		foreach ( array( 'error', 'fail', 'خطا', 'ناموفق' ) as $keyword ) {
			if ( mb_strpos( $lower, $keyword ) !== false ) {
				return 'hesabfa-log-row-error';
			}
		}
		foreach ( array( 'warning', 'هشدار' ) as $keyword ) {
			if ( mb_strpos( $lower, $keyword ) !== false ) {
				return 'hesabfa-log-row-warning';
			}
		}

		return '';
	}

    public static function ShowTableLog( $logFileContent, $currentLogDate = '' ) {
        $entries = self::hesabfa_parse_log_entries( $logFileContent );
        $count   = count( $entries );

        echo '<div class="hesabfa-log-meta">';
        /* translators: %d: Number of log entries. */
        echo '<span class="hesabfa-log-count">' . esc_html( 1 === $count ? __( '1 log entry', 'hesabfa' ) : sprintf( __( '%d log entries', 'hesabfa' ), $count ) ) . '</span>';
        if ( $count > 0 ) {
            $searchLabel = __('Search in log messages…', 'hesabfa');
            echo '<input type="search" id="hesabfa-log-search" class="regular-text hesabfa-log-search" aria-label="' . esc_attr($searchLabel) . '" placeholder="' . esc_attr($searchLabel) . '">';
            echo '<label for="hesabfa-log-errors-only"><input type="checkbox" id="hesabfa-log-errors-only"> ' . esc_html__( 'Errors only', 'hesabfa' ) . '</label>';
        }
        echo '</div>';

        if ( $count === 0 ) {
            echo '<div class="hesabfa-empty-state">' . esc_html__( 'No log data found for this date.', 'hesabfa' ) . '</div>';
            return;
        }

        echo '<div class="table-wrapper hesabfa-log-table-wrapper" dir="ltr">';
        echo '<table id="hesabfa-log-table" class="widefat" style="width: 100%; text-align: left;">';
        echo '<thead><tr>
                <th width="160">' . esc_html__( 'Date & time', 'hesabfa' ) . '</th>
                <th width="220">' . esc_html__( 'User', 'hesabfa' ) . '</th>
                <th>' . esc_html__( 'Message', 'hesabfa' ) . '</th>
              </tr></thead><tbody>';

        foreach ( $entries as $entry ) {
            $rowClass   = self::hesabfa_log_severity_class( $entry['message'] );
            $searchText = mb_strtolower( $entry['date'] . ' ' . $entry['user'] . ' ' . $entry['email'] . ' ' . $entry['message'] );

            echo '<tr class="' . esc_attr( $rowClass ) . '" data-search="' . esc_attr( $searchText ) . '">';
            echo '<td>' . esc_html( $entry['date'] ) . '</td>';
            echo '<td>' . esc_html( $entry['user'] ) . '<br>(' . esc_html( $entry['email'] ) . ')</td>';
            echo '<td class="hesabfa-log-message">' . nl2br( esc_html( $entry['message'] ) ) . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table></div>';
        echo '<div id="hesabfa-log-no-matches" class="hesabfa-empty-state" role="status" hidden>' . esc_html__( 'No matching log entries.', 'hesabfa' ) . '</div>';
        ?>
        <?php
    }

    public static function ShowLogHistoryForm( $currentLogDate = '' ) {
        $historyDates = array_slice( hesabfaLogService::getLogDates(), 0, 10 );

        if ( empty( $historyDates ) ) {
            echo '<p class="hesabfa-p mb-0">' . esc_html__( 'No log history available yet.', 'hesabfa' ) . '</p>';
            return;
        }

        echo '<form method="post" class="hesabfa-log-history">';
        foreach ( $historyDates as $date ) {
            $activeClass = ( $date === $currentLogDate ) ? ' active' : '';
            echo '<button type="submit" name="changeLogFile" value="' . esc_attr( $date ) . '" class="button button-secondary hesabfa-f' . esc_attr( $activeClass ) . '">' . esc_html( $date ) . '</button>';
        }
        echo '</form>';
    }

	public static function hesabfa_get_price_lists() {
		static $cache = null;
		if ( $cache !== null ) {
			return $cache;
		}
		return $cache = self::hesabfa_get_price_lists_uncached();
	}

	private static function hesabfa_get_price_lists_uncached() {
		$hesabfa_api = new hesabfa_Api();
		$priceLists  = $hesabfa_api->settingGetPriceLists();

		$available_price_lists = array();
		$available_price_lists[''] = __( 'Default sell price', 'hesabfa' );

		if ( ! empty( $priceLists->Success ) && is_array( $priceLists->Result ?? null ) ) {
			foreach ( $priceLists->Result as $priceList ) {
				if (!(is_string($priceList->Title ?? null) && is_string($priceList->Currency ?? null))) continue;
				$available_price_lists[ $priceList->Title ] = $priceList->Title . ' (' . $priceList->Currency . ')';
			}

			return $available_price_lists;
		}

		hesabfaLogService::writeLogStr( 'Cannot get price lists. Code: ' . hesabfa_Api::diagnosticCode( $priceLists ) );

		return $available_price_lists;
	}

	public static function hesabfa_get_warehouses() {
		static $cache = null;
		if ( $cache !== null ) {
			return $cache;
		}
		return $cache = self::hesabfa_get_warehouses_uncached();
	}

	private static function hesabfa_get_warehouses_uncached() {
		$hesabfa_api = new hesabfa_Api();
		$warehouses     = $hesabfa_api->settingGetWarehouses();

		if ( is_object( $warehouses ) && $warehouses->ErrorCode == 199 ) {
			$available_warehouses        = array();
			$available_warehouses[ - 1 ] = __( 'Accounting quantity (Total inventory)', 'hesabfa' );

			return $available_warehouses;
		}

		if ( ! empty( $warehouses->Success ) && is_array( $warehouses->Result ?? null ) ) {
			$available_warehouses        = array();
			$available_warehouses[ - 1 ] = __( 'Accounting quantity (Total inventory)', 'hesabfa' );
			foreach ( $warehouses->Result as $warehouse ) {
				if (!(is_scalar($warehouse->Code ?? null) && is_string($warehouse->Name ?? null))) continue;
				$available_warehouses[ $warehouse->Code ] = $warehouse->Name;
			}

			return $available_warehouses;
		} else {
			hesabfa_Html_output::notice( __( 'Cannot get warehouses.', 'hesabfa' ), 'error' );
			hesabfaLogService::log( array("Cannot get warehouses. Error Code: $warehouses->ErrorCode. Error Message: .$warehouses->ErrorMessage.") );

			return array( '0' => __( 'Cannot get warehouses.', 'hesabfa' ) );
		}
	}

}
hesabfa_Setting::init();
