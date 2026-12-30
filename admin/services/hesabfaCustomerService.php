<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfaCustomerService
{
    public static $countries;
    public static $states;
    public static function mapCustomer($code, $id_customer, $type = 'first', $id_order = '', $additionalFields = array()): hesabfa_Contact
    {
        self::getCountriesAndStates();
        $func = new hesabfa_Admin_Functions();

        $customer = new WC_Customer($id_customer);
        $order = wc_get_order($id_order);
        $firstName = $customer->get_first_name() ? $customer->get_first_name() : $customer->get_billing_first_name();
        $lastName = $customer->get_last_name() ? $customer->get_last_name() : $customer->get_billing_last_name();

        if ($order && !$firstName && !$lastName) {
            $firstName = $order->get_billing_first_name();
            $lastName = $order->get_billing_last_name();
        }
        $phone = $customer->get_billing_phone() ?: ($order ? $order->get_billing_phone() : '');
        $email = $customer->get_email() ?: ($order ? $order->get_billing_email() : '');

        $name = $firstName . ' ' . $lastName;
        $nodeFamily = get_option('hesabfa_contact_automatic_save_node_family', 'yes') == 'yes'? 'اشخاص:' . trim((string) get_option('hesabfa_contact_node_family', 'مشتریان فروشگاه آنلاین')) : '';

        $checkout_fields = hesabfaCustomerService::getAdditionalCheckoutFileds($id_order);

        $NationalCode = '';
        $EconomicCode = '';
        $RegistrationNumber = '';
        $Website = '';
        $Mobile = '';

        if(isset($checkout_fields['NationalCode']) && $checkout_fields['NationalCode'] ) $NationalCode = $checkout_fields['NationalCode'];
        if(isset($checkout_fields['EconomicCode']) && $checkout_fields['EconomicCode']) $EconomicCode = $checkout_fields['EconomicCode'];
        if(isset($checkout_fields['RegistrationNumber']) && $checkout_fields['RegistrationNumber']) $RegistrationNumber = $checkout_fields['RegistrationNumber'];
        if(isset($checkout_fields['Website']) && $checkout_fields['Website']) $Website = $checkout_fields['Website'];
        if(isset($checkout_fields['Phone']) && $checkout_fields['Phone']) $Mobile = $checkout_fields['Phone'];

        if (empty($name) || $name === ' ') $name = __('Not Defined', 'hesabfa');

        $hesabfaCustomer = new hesabfa_Contact();

        if(!$order) $type = 'register';

        if($type != null) {
            switch ($type) {
                case 'register':
                    $country_name = self::countryName($customer->get_billing_country());
                    $state_name = self::stateName($customer->get_billing_country(), $customer->get_billing_state());

                    $city = $customer->get_billing_city();
                    if(preg_match('/^[0-9]+$/', $city))
                        $city = $func->get_state_city_term_name($customer->get_billing_city());

                    $state_name = $func->convertStateNameToPersian($state_name);

                    $hesabfaCustomer->Code = $code;
                    $hesabfaCustomer->Name = $name;
                    $hesabfaCustomer->FirstName = hesabfa_Validation::contactNameValidation($firstName);
                    $hesabfaCustomer->LastName = hesabfa_Validation::contactNameValidation($lastName);
                    $hesabfaCustomer->ContactType = 1;
                    $hesabfaCustomer->NodeFamily = $nodeFamily;
                    $hesabfaCustomer->NationalCode = $NationalCode;
                    $hesabfaCustomer->EconomicCode = $EconomicCode;
                    $hesabfaCustomer->RegistrationNumber = $RegistrationNumber;
                    $hesabfaCustomer->Website = $Website;
                    $hesabfaCustomer->Company = hesabfa_Validation::contactCompanyValidation($customer->get_billing_company());
                    $hesabfaCustomer->Address = hesabfa_Validation::contactAddressValidation(self::joinAddress($customer->get_billing_address_1(), $customer->get_billing_address_2()));
                    $hesabfaCustomer->Country = hesabfa_Validation::contactCountryValidation($country_name);
                    $hesabfaCustomer->PostalCode = hesabfa_Validation::contactPostalCodeValidation($customer->get_billing_postcode());
                    $hesabfaCustomer->Phone = hesabfa_Validation::contactPhoneValidation($customer->get_billing_phone());
                    $hesabfaCustomer->Email = hesabfa_Validation::contactEmailValidation($customer->get_email());
                    $hesabfaCustomer->Tag = wp_json_encode(array('id_customer' => $id_customer));
                    $hesabfaCustomer->Note = __('Customer ID in OnlineStore: ', 'hesabfa') . $id_customer;

                    if(strlen($Mobile) > 0)
                        $hesabfaCustomer->Mobile = hesabfa_Validation::contactPhoneValidation($Mobile);
                    if(get_option('hesabfa_copy_contact_phone_in_mobile') == 1 || get_option('hesabfa_copy_contact_phone_in_mobile') == 'yes')
                        $hesabfaCustomer->Mobile = $hesabfaCustomer->Phone;
                    break;
                case 'first':
                case 'billing':
                    $country_name = self::countryName($order->get_billing_country());
                    $state_name = self::stateName($order->get_billing_country(), $order->get_billing_state());
                    $fullAddress = self::joinAddress($order->get_billing_address_1(), $order->get_billing_address_2());
                    $postalCode = $order->get_billing_postcode();
                    if(strlen($fullAddress) < 5) {
                        $fullAddress = self::joinAddress($customer->get_billing_address_1(), $customer->get_billing_address_2());
                    }
                    if(empty($country_name))
                        $country_name = self::countryName($customer->get_billing_country());
                    if(empty($state_name))
                        $state_name = self::stateName($customer->get_billing_country(), $customer->get_billing_state());
                    if(empty($postalCode))
                        $postalCode = $customer->get_billing_postcode();

                    $city = $order->get_billing_city();
                    if(preg_match('/^[0-9]+$/', $city)) {
                        $city = $func->get_state_city_term_name($order->get_billing_city());
                    }

                    $state_name = $func->convertStateNameToPersian($state_name);

                    $hesabfaCustomer->Code = $code;
                    $hesabfaCustomer->Name = $name;
                    $hesabfaCustomer->FirstName = hesabfa_Validation::contactNameValidation($firstName);
                    $hesabfaCustomer->LastName = hesabfa_Validation::contactNameValidation($lastName);
                    $hesabfaCustomer->ContactType = 1;
                    $hesabfaCustomer->NodeFamily = $nodeFamily;
                    $hesabfaCustomer->NationalCode = $NationalCode;
                    $hesabfaCustomer->EconomicCode = $EconomicCode;
                    $hesabfaCustomer->RegistrationNumber = $RegistrationNumber;
                    $hesabfaCustomer->Website = $Website;
                    $hesabfaCustomer->Company = hesabfa_Validation::contactCompanyValidation($customer->get_billing_company());
                    $hesabfaCustomer->Address = hesabfa_Validation::contactAddressValidation($fullAddress);
                    $hesabfaCustomer->City = hesabfa_Validation::contactCityValidation($city);
                    $hesabfaCustomer->State = hesabfa_Validation::contactStateValidation($state_name);
                    $hesabfaCustomer->Country = hesabfa_Validation::contactCountryValidation($country_name);
                    $hesabfaCustomer->PostalCode = hesabfa_Validation::contactPostalCodeValidation($postalCode);
                    $hesabfaCustomer->Phone = hesabfa_Validation::contactPhoneValidation($phone);
                    $hesabfaCustomer->Email = hesabfa_Validation::contactEmailValidation($email);
                    $hesabfaCustomer->Tag = wp_json_encode(array('id_customer' => $id_customer));
                    $hesabfaCustomer->Note = __('Customer ID in OnlineStore: ', 'hesabfa') . $id_customer;

                    if(strlen($Mobile) > 0)
                        $hesabfaCustomer->Mobile = hesabfa_Validation::contactPhoneValidation($Mobile);
                    if(get_option('hesabfa_copy_contact_phone_in_mobile') == 1 || get_option('hesabfa_copy_contact_phone_in_mobile') == 'yes')
                        $hesabfaCustomer->Mobile = $hesabfaCustomer->Phone;
                    break;
                case 'shipping':
                    $country_name = self::countryName($order->get_shipping_country());

                    $state_name = $order->get_shipping_state();

                    if(empty($state_name))
                        $state_name = self::stateName($order->get_shipping_country(), $order->get_shipping_state());

                    $fullAddress = self::joinAddress($order->get_shipping_address_1(), $order->get_shipping_address_2());
                    $postalCode = $order->get_shipping_postcode();

                    if(strlen($fullAddress) < 5)
                        $fullAddress = self::joinAddress($customer->get_billing_address_1(), $customer->get_billing_address_2());
                    if(empty($country_name))
                        $country_name = self::countryName($customer->get_billing_country());
                    if(empty($state_name))
                        $state_name = self::stateName($customer->get_billing_country(), $customer->get_billing_state());
                    if(empty($postalCode))
                        $postalCode = $customer->get_shipping_postcode();

                    $city = $order->get_shipping_city();
                    if(preg_match('/^[0-9]+$/', $city)) {
                        $city = $func->get_state_city_term_name($order->get_shipping_city());
                    }

                    $state_name = $func->convertStateNameToPersian($state_name);

                    $hesabfaCustomer->Code = $code;
                    $hesabfaCustomer->Name = $name;
                    $hesabfaCustomer->FirstName = hesabfa_Validation::contactNameValidation($firstName);
                    $hesabfaCustomer->LastName = hesabfa_Validation::contactNameValidation($lastName);
                    $hesabfaCustomer->ContactType = 1;
                    $hesabfaCustomer->NodeFamily = $nodeFamily;
                    $hesabfaCustomer->NationalCode = $NationalCode;
                    $hesabfaCustomer->EconomicCode = $EconomicCode;
                    $hesabfaCustomer->RegistrationNumber = $RegistrationNumber;
                    $hesabfaCustomer->Website = $Website;
                    $hesabfaCustomer->Company = hesabfa_Validation::contactCompanyValidation($customer->get_shipping_company());
                    $hesabfaCustomer->Address = hesabfa_Validation::contactAddressValidation($fullAddress);
                    $hesabfaCustomer->City = hesabfa_Validation::contactCityValidation($city);
                    $hesabfaCustomer->State = hesabfa_Validation::contactStateValidation($state_name);
                    $hesabfaCustomer->Country = hesabfa_Validation::contactCountryValidation($country_name);
                    $hesabfaCustomer->PostalCode = hesabfa_Validation::contactPostalCodeValidation($postalCode);
                    $hesabfaCustomer->Phone = hesabfa_Validation::contactPhoneValidation($phone);
                    $hesabfaCustomer->Email = hesabfa_Validation::contactEmailValidation($email);
                    $hesabfaCustomer->Tag = wp_json_encode(array('id_customer' => $id_customer));
                    $hesabfaCustomer->Note = __('Customer ID in OnlineStore: ', 'hesabfa') . $id_customer;

                    if(strlen($Mobile) > 0)
                        $hesabfaCustomer->Mobile = hesabfa_Validation::contactPhoneValidation($Mobile);
                    if(get_option('hesabfa_copy_contact_phone_in_mobile') == 1 || get_option('hesabfa_copy_contact_phone_in_mobile') == 'yes')
                        $hesabfaCustomer->Mobile = $hesabfaCustomer->Phone;
                    break;
            }
        }

        return self::correctCustomerData($hesabfaCustomer);
    }
    public static function mapGuestCustomer($code, $id_order, $additionalFields = array()): hesabfa_Contact
    {
        $order = new WC_Order($id_order);
        $func = new hesabfa_Admin_Functions();

        $name = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
        if (empty($order->get_billing_first_name()) && empty($order->get_billing_last_name())) {
            $name = __('Guest Customer', 'hesabfa');
        }
        $nodeFamily = get_option('hesabfa_contact_automatic_save_node_family', 'yes') == 'yes'? 'اشخاص:' . trim((string) get_option('hesabfa_contact_node_family', 'مشتریان فروشگاه آنلاین')) : '';

        $checkout_fields = hesabfaCustomerService::getAdditionalCheckoutFileds($id_order);

        $NationalCode = '';
        $EconomicCode = '';
        $RegistrationNumber = '';
        $Website = '';
        $Mobile = '';
        $state_name = '';

        if(isset($checkout_fields['NationalCode']) && $checkout_fields['NationalCode'] ) $NationalCode = $checkout_fields['NationalCode'];
        if(isset($checkout_fields['EconomicCode']) && $checkout_fields['EconomicCode']) $EconomicCode = $checkout_fields['EconomicCode'];
        if(isset($checkout_fields['RegistrationNumber']) && $checkout_fields['RegistrationNumber']) $RegistrationNumber = $checkout_fields['RegistrationNumber'];
        if(isset($checkout_fields['Website']) && $checkout_fields['Website']) $Website = $checkout_fields['Website'];
        if(isset($checkout_fields['Phone']) && $checkout_fields['Phone']) $Mobile = $checkout_fields['Phone'];

        self::getCountriesAndStates();
        $country_name = self::countryName($order->get_billing_country());
        $state_name = self::stateName($order->get_billing_country(), $order->get_billing_state());
        if(!$state_name) $state_name = $order->get_billing_state();

        $city = $order->get_billing_city();
        if(preg_match('/^[0-9]+$/', $city)) {
            $city = $func->get_state_city_term_name($order->get_billing_city());
        }

        $fullAddress = self::joinAddress($order->get_billing_address_1(), $order->get_billing_address_2());

        $state_name = $func->convertStateNameToPersian($state_name);

        $hesabfaCustomer = new hesabfa_Contact();

        $hesabfaCustomer->Code = $code;
        $hesabfaCustomer->Name = $name;
        $hesabfaCustomer->FirstName = hesabfa_Validation::contactNameValidation($order->get_billing_first_name());
        $hesabfaCustomer->LastName = hesabfa_Validation::contactNameValidation($order->get_billing_last_name());
        $hesabfaCustomer->ContactType = 1;
        $hesabfaCustomer->NationalCode = $NationalCode;
        $hesabfaCustomer->EconomicCode = $EconomicCode;
        $hesabfaCustomer->RegistrationNumber = $RegistrationNumber;
        $hesabfaCustomer->Website = $Website;
        $hesabfaCustomer->NodeFamily = $nodeFamily;
        $hesabfaCustomer->Address = hesabfa_Validation::contactAddressValidation($fullAddress);
        $hesabfaCustomer->City = hesabfa_Validation::contactCityValidation($city);
        $hesabfaCustomer->State = hesabfa_Validation::contactStateValidation($state_name);
        $hesabfaCustomer->Country = hesabfa_Validation::contactCountryValidation($country_name);
        $hesabfaCustomer->PostalCode = hesabfa_Validation::contactPostalCodeValidation($order->get_billing_postcode());
        $hesabfaCustomer->Phone = hesabfa_Validation::contactPhoneValidation($order->get_billing_phone());
        $hesabfaCustomer->Email = hesabfa_Validation::contactEmailValidation($order->get_billing_email());
        $hesabfaCustomer->Tag = wp_json_encode(array('id_customer' => 0));
        $hesabfaCustomer->Note = __('Customer registered as a GuestCustomer.', 'hesabfa');

        if (get_option('hesabfa_contact_address_status') == 2) {
            $hesabfaCustomer->Company = hesabfa_Validation::contactCompanyValidation($order->get_billing_company());
        } elseif (get_option('hesabfa_contact_address_status') == 3) {
            $hesabfaCustomer->Company = hesabfa_Validation::contactCompanyValidation($order->get_shipping_company());
        }

        if(strlen($Mobile) > 0)
            $hesabfaCustomer->Mobile = hesabfa_Validation::contactPhoneValidation($Mobile);
        if(get_option('hesabfa_copy_contact_phone_in_mobile') == 1 || get_option('hesabfa_copy_contact_phone_in_mobile') == 'yes')
            $hesabfaCustomer->Mobile = $hesabfaCustomer->Phone;

        return self::correctCustomerData($hesabfaCustomer);
    }
    private static function getMobileFromPhone($phone) {
        if(preg_match("/^09\d{9}$/", $phone))
            return $phone;
        else if(preg_match("/^9\d{9}$/", $phone))
            return '0' . $phone;
        else if(preg_match("/^989\d{9}$/", $phone))
            return str_replace('98', '0' ,$phone);
        else return '';
    }
    private static function correctCustomerData(hesabfa_Contact $hesabfaCustomer): hesabfa_Contact {
        if(isset($hesabfaCustomer->Phone) && $hesabfaCustomer->Phone == '')                unset($hesabfaCustomer->Phone);
        if(isset($hesabfaCustomer->Mobile) && $hesabfaCustomer->Mobile == '')              unset($hesabfaCustomer->Mobile);
        if(isset($hesabfaCustomer->Email) && $hesabfaCustomer->Email == '')                unset($hesabfaCustomer->Email);
        if(isset($hesabfaCustomer->Address) && $hesabfaCustomer->Address == '')            unset($hesabfaCustomer->Address);
        if(isset($hesabfaCustomer->PostalCode) && $hesabfaCustomer->PostalCode == '')      unset($hesabfaCustomer->PostalCode);
        if(isset($hesabfaCustomer->City) && $hesabfaCustomer->City == '')                  unset($hesabfaCustomer->City);
        if(isset($hesabfaCustomer->State) && $hesabfaCustomer->State == '')                unset($hesabfaCustomer->State);
        if(isset($hesabfaCustomer->Country) && $hesabfaCustomer->Country == '')            unset($hesabfaCustomer->Country);

        return $hesabfaCustomer;
    }
    private static function joinAddress($line1, $line2): string
    {
        return implode(' - ', array_filter(array(trim((string) $line1), trim((string) $line2)), 'strlen'));
    }

    private static function countryName($countryCode): string
    {
        return (string) (self::$countries[(string) $countryCode] ?? '');
    }

    private static function stateName($countryCode, $stateCode): string
    {
        $states = self::$states[(string) $countryCode] ?? null;
        return is_array($states) ? (string) ($states[(string) $stateCode] ?? '') : '';
    }

    private static function getCountriesAndStates()
    {
        if (!isset(self::$countries)) {
            $countries_obj = new WC_Countries();
            self::$countries = $countries_obj->get_countries();
            self::$states = $countries_obj->get_states();
        }
    }
    private static function getAdditionalCheckoutFileds($id_order) {
        $order = wc_get_order($id_order);
        if (!$order) return array();

        $NationalCode = '_billing_hesabfa_national_code';
        $EconomicCode = '_billing_hesabfa_economic_code';
        $RegistrationNumber = '_billing_hesabfa_registeration_number';
        $Website = '_billing_hesabfa_website';
        $Phone = '_billing_hesabfa_phone';

		$NationalCode_isActive = get_option('hesabfa_contact_NationalCode_checkbox_hesabfa');
        $EconomicCode_isActive = get_option('hesabfa_contact_EconomicCode_checkbox_hesabfa');
        $RegistrationNumber_isActive = get_option('hesabfa_contact_RegistrationNumber_checkbox_hesabfa');
        $Website_isActive = get_option('hesabfa_contact_Website_checkbox_hesabfa');
        $Phone_isActive = get_option('hesabfa_contact_Phone_checkbox_hesabfa');

        $add_additional_fileds = get_option('hesabfa_contact_add_additional_checkout_fields_hesabfa');
        $fields = array();

        if($add_additional_fileds == '1') {
            $fields['NationalCode'] = $order->get_meta($NationalCode, true) ?? null;
            $fields['EconomicCode'] = $order->get_meta($EconomicCode, true) ?? null;
            $fields['RegistrationNumber'] = $order->get_meta($RegistrationNumber, true) ?? null;
            $fields['Website'] = $order->get_meta($Website, true) ?? null;
            $fields['Phone'] = $order->get_meta($Phone, true) ?? null;
        } elseif($add_additional_fileds == '2') {
            $NationalCode = get_option('hesabfa_contact_NationalCode_text_hesabfa');
            $EconomicCode = get_option('hesabfa_contact_EconomicCode_text_hesabfa');
            $RegistrationNumber = get_option('hesabfa_contact_RegistrationNumber_text_hesabfa');
            $Website = get_option('hesabfa_contact_Website_text_hesabfa');
            $Phone = get_option('hesabfa_contact_Phone_text_hesabfa');

            if($NationalCode_isActive == 'yes' && $NationalCode)
                $fields['NationalCode'] = $order->get_meta($NationalCode, true) ?? null;

            if($EconomicCode_isActive == 'yes' && $EconomicCode)
                $fields['EconomicCode'] = $order->get_meta($EconomicCode, true) ?? null;

            if($RegistrationNumber_isActive == 'yes' && $RegistrationNumber)
                $fields['RegistrationNumber'] = $order->get_meta($RegistrationNumber, true) ?? null;

            if($Website_isActive == 'yes' && $Website)
                $fields['Website'] = $order->get_meta($Website, true) ?? null;

            if($Phone_isActive == 'yes' && $Phone)
                $fields['Phone'] = $order->get_meta($Phone, true) ?? null;
        }
        return $fields;
    }
}
