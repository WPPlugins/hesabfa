<?php

if (!defined('ABSPATH')) {
    exit;
}

include_once(plugin_dir_path(__DIR__) . 'admin/partials/hesabfa-adaptaion-plugins.php');

class hesabfa_Validation
{
    public static function itemNameValidation($name)
    {
        $name = self::formatFarsiNumbers($name);
        return self::remove_emoji($name, 199);
    }
    public static function formatFarsiNumbers($str) {
        if (!is_scalar($str)) return '';
        return strtr((string) $str, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
    }

    public static function itemBarcodeValidation($barcode)
    {
        $barcode = self::formatFarsiNumbers($barcode);
        return mb_substr((string) $barcode, 0, 999);
    }
    public static function contactCompanyValidation($company) {return mb_substr((string) $company, 0, 99);}
    public static function contactNameValidation($name) {return mb_substr((string) $name, 0, 49);}
    public static function contactAddressValidation($address) {return mb_substr((string) $address, 0, 149);}
    public static function contactCountryValidation($country) {return mb_substr((string) $country, 0, 49);}
    public static function contactStateValidation($state) {
        return self::locationName($state, 'get_state');
    }

    public static function contactCityValidation($city)
    {
        return self::locationName($city, 'get_city');
    }

    private static function locationName($value, string $method): string
    {
        if (is_numeric($value) && function_exists('PWS') && Hesabfa_Adaptaion_Plugins::isPersianWoocommerceShippingActive()) {
            try {
                $shipping = PWS();
                if (is_callable([$shipping, $method])) {
                    $name = call_user_func([$shipping, $method], $value);
                    if (is_string($name) && $name !== '') {
                        $value = $name;
                    }
                }
            } catch (Throwable $e) {
                hesabfaLogService::exception('Shipping location', $e);
            }
        }
        return is_scalar($value) ? mb_substr((string) $value, 0, 49) : '';
    }

    public static function contactPostalCodeValidation($postalCode)
    {
        $postalCode = self::formatFarsiNumbers($postalCode);
        $postalCode = preg_replace('/[^0-9]/', '', $postalCode);
        return mb_substr($postalCode, 0, 10);
    }
    public static function contactPhoneValidation($phone)
    {
        return mb_substr(self::canonicalPhone($phone), 0, 14);
    }

    public static function canonicalPhone($phone): string
    {
        $phone = preg_replace('/[^0-9]/', '', self::formatFarsiNumbers((string) $phone));

        if (preg_match('/^(?:0098|98|0)?(9\d{9})$/', $phone, $m)) {
            return '0' . $m[1];
        }

        return $phone;
    }
    public static function contactEmailValidation($email)
    {
        if (!is_string($email) || $email === '') return '';
        $isValid = true;
        $atIndex = strrpos($email, "@");
        if (is_bool($atIndex) && !$atIndex) {
            $isValid = false;
        } else {
            $domain = substr($email, $atIndex + 1);
            $local = substr($email, 0, $atIndex);
            $localLen = strlen($local);
            $domainLen = strlen($domain);
            if ($localLen < 1 || $localLen > 64) {
                $isValid = false;
            } else if ($domainLen < 1 || $domainLen > 255) {
                $isValid = false;
            } else if ($local[0] == '.' || $local[$localLen - 1] == '.') {
                $isValid = false;
            } else if (preg_match('/\\.\\./', $local)) {
                $isValid = false;
            } else if (!preg_match('/^[A-Za-z0-9\\-\\.]+$/', $domain)) {
                $isValid = false;
            } else if (preg_match('/\\.\\./', $domain)) {
                $isValid = false;
            } else if
            (!preg_match('/^(\\\\.|[A-Za-z0-9!#%&`_=\\/$\'*+?^{}|~.-])+$/',
                str_replace("\\\\", "", $local))) {
                if (!preg_match('/^"(\\\\"|[^"])+"$/',
                    str_replace("\\\\", "", $local))) {
                    $isValid = false;
                }
            }
        }

        if ($isValid) {
            return $email;
        } else {
            return '';
        }
    }
    public static function invoiceItemDescriptionValidation($description) {
        return self::remove_emoji($description, 249);
    }
    public static function remove_emoji($string, $length = 200) : string
    {
        if (!is_scalar($string)) return '';
        $text = preg_replace('/[\x{1F100}-\x{1F1FF}\x{1F300}-\x{1F64F}\x{1F680}-\x{1F6FF}\x{1F900}-\x{1F9FF}\x{2600}-\x{27BF}\x{1F7E9}-\x{1F7EF}]/u', '', (string) $string);
        return mb_substr($text ?? '', 0, $length);
    }

    function checkDateFormat($dateStr) {
        $gregorianRegex = '/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])\s([01]\d|2[0-3]):([0-5]\d):([0-5]\d)$/';
        $jalaliRegex = '/^(13|14)\d{2}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])\s([01]\d|2[0-3]):([0-5]\d):([0-5]\d)$/';

        if (preg_match($jalaliRegex, $dateStr)) {
            return "Jalali";
        }
        elseif (preg_match($gregorianRegex, $dateStr)) {
            return "Gregorian";
        }
        else {
            return "Invalid format";
        }
    }

    public static function nationalCodeError($nationalCode): string
    {
        $nationalCode = self::formatFarsiNumbers(trim((string) $nationalCode));
        $invalid = __('please enter a valid national code', 'hesabfa');

        if (!preg_match('/^\d{10}$/', $nationalCode) || preg_match('/^(\d)\1{9}$/', $nationalCode)) {
            return $invalid;
        }

        $summation = 0;
        for ($i = 0, $j = 10; $i < 9; $i++, $j--) {
            $summation += ((int) $nationalCode[$i]) * $j;
        }
        $controlDigit = (int) $nationalCode[9];
        $retrieve = $summation % 11;
        $expected = $retrieve < 2 ? $retrieve : 11 - $retrieve;

        return $controlDigit === $expected ? '' : $invalid;
    }

    public static function websiteError($website): string
    {
        $website = trim((string) $website);
        if ($website !== '' && !preg_match('#^https?://#i', $website)) {
            $website = 'https://' . $website;
        }
        return filter_var($website, FILTER_VALIDATE_URL) ? '' : __('please enter a valid Website URL', 'hesabfa');
    }

    public function nationalCodeWithPhoneError($nationalCode, $billingMobile = ''): string
    {
        if ((string) $billingMobile === '') {
            return __('please enter a valid mobile', 'hesabfa');
        }

        $api = new hesabfa_Api();
        $res = $api->credit();
        if (empty($res->Success)) {
            return '';
        }
        if ($res->Result < 2) {
            hesabfaLogService::writeLogStr('Not Enough Tokens For Inquiry - تعداد توکن برای سامانه استعلام ناکافی است');
            return '';
        }

        $formattedMobile = $this->convertPersianDigitsToEnglish($billingMobile);
        $formattedMobile = $this->formatPhoneNumber($formattedMobile);

        $response = $api->checkMobileAndNationalCode(self::formatFarsiNumbers((string) $nationalCode), $formattedMobile);
        if (empty($response->Success)) {
            hesabfaLogService::writeLogStr('Error Occurred in Checking Mobile and NationalCode. ErrorCode: ' . ($response->ErrorCode ?? '') . " - ErrorMessage: " . ($response->ErrorMessage ?? ''));
            return '';
        }
        if (($response->Result->Status ?? 0) == 1 && ($response->Result->Data->Matched ?? 1) != 1) {
            return __("mobile and national code don't match", 'hesabfa');
        }
        return '';
    }

    function checkNationalCode($NationalCode): void
    {
        $error = self::nationalCodeError($NationalCode);
        if ($error !== '') wc_add_notice($error, 'error');
    }

    function checkWebsite($Website): void
    {
        $error = self::websiteError($Website);
        if ($error !== '') wc_add_notice($error, 'error');
    }

    function checkNationalCodeWithPhone($nationalCode, $billingMobile = ''): void
    {
        $error = $this->nationalCodeWithPhoneError($nationalCode, $billingMobile);
        if ($error !== '') wc_add_notice($error, 'error');
    }

    function normalizePhoneNumber($phone)
    {
        $phone = self::formatFarsiNumbers($phone);

        $phone = preg_replace('/\D/', '', $phone);

        if (substr($phone, 0, 4) === '0098') {
            $phone = substr($phone, 4);
        } elseif (substr($phone, 0, 3) === '098') {
            $phone = substr($phone, 3);
        } elseif (substr($phone, 0, 2) === '98') {
            $phone = substr($phone, 2);
        }

        if (substr($phone, 0, 1) !== '0') {
            $phone = '0' . $phone;
        }

        $phone = substr($phone, -11);

        return $phone;
    }

    function formatTransactionFee($transactionFee, $amount): float
    {
        $percent = str_replace(',', '.', $this->convertPersianDigitsToEnglish((string) $transactionFee));
        if (!is_numeric($percent)) {
            return 0.0;
        }
        $percent = (float) $percent;
        if ($percent <= 0 || $percent >= 100) {
            if ($percent >= 100) {
                hesabfaLogService::writeLogStr("Transaction fee setting '$transactionFee' is not a percentage between 0 and 100 - ignored.");
            }
            return 0.0;
        }
        $fee = round($percent / 100 * (float) $amount);
        return $fee < 1 ? 0.0 : $fee;
    }

    function formatPhoneNumber($phoneNumber) {
        $phoneNumber = preg_replace('/\D/', '', $phoneNumber);

        if (substr($phoneNumber, 0, 2) == '98') {
            $phoneNumber = substr($phoneNumber, 2);
        }

        if (substr($phoneNumber, 0, 1) == '9' && strlen($phoneNumber) == 10) {
            $phoneNumber = '0' . $phoneNumber;
        }

        return $phoneNumber;
    }

     function convertPersianDigitsToEnglish($inputString) {
        $newNumbers = range(0, 9);
        $persianDecimal = array('&#1776;', '&#1777;', '&#1778;', '&#1779;', '&#1780;', '&#1781;', '&#1782;', '&#1783;', '&#1784;', '&#1785;');
        $arabicDecimal  = array('&#1632;', '&#1633;', '&#1634;', '&#1635;', '&#1636;', '&#1637;', '&#1638;', '&#1639;', '&#1640;', '&#1641;');
        $arabic  = array('٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩');
        $persian = array('۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹');

        $string =  str_replace($persianDecimal, $newNumbers, $inputString);
        $string =  str_replace($arabicDecimal, $newNumbers, $string);
        $string =  str_replace($persian, $newNumbers, $string);

        return str_replace($arabic, $newNumbers, $string);
    }

     function jalali_to_gregorian($jalali_datetime) {
        list($jalali_date, $time) = explode(' ', $jalali_datetime);
        list($jy, $jm, $jd) = explode('-', $jalali_date);

        $g_days_in_month = array(31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31);
        $j_days_in_month = array(31, 31, 31, 31, 31, 31, 30, 30, 30, 30, 30, 29);

        $jy -= 979;
        $jm -= 1;
        $jd -= 1;

        $j_day_no = 365 * $jy + floor($jy / 33) * 8 + floor(($jy % 33 + 3) / 4);

        for ($i = 0; $i < $jm; ++$i) {
            $j_day_no += $j_days_in_month[$i];
        }

        $j_day_no += $jd;

        $g_day_no = $j_day_no + 79;

        $gy = 1600 + 400 * floor($g_day_no / 146097);
        $g_day_no = $g_day_no % 146097;

        $leap = true;

        if ($g_day_no >= 36525)
        {
            $g_day_no--;
            $gy += 100 * floor($g_day_no / 36524);
            $g_day_no = $g_day_no % 36524;

            if ($g_day_no >= 365) {
                $g_day_no++;
            } else {
                $leap = false;
            }
        }

        $gy += 4 * floor($g_day_no / 1461);
        $g_day_no %= 1461;

        if ($g_day_no >= 366) {
            $leap = false;
            $g_day_no--;
            $gy += floor($g_day_no / 365);
            $g_day_no = $g_day_no % 365;
        }

        for ($i = 0; $g_day_no >= $g_days_in_month[$i] + ($i == 1 && $leap); $i++) {
            $g_day_no -= $g_days_in_month[$i] + ($i == 1 && $leap);
        }

        $gm = $i + 1;
        $gd = $g_day_no + 1;

        $gregorian_datetime = sprintf('%04d-%02d-%02d %s', $gy, $gm, $gd, $time);

        return $gregorian_datetime;
    }
}
