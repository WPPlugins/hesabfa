<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfa_ErrorMessage
{
    public const INTERNAL_SERVER_ERROR = "Internal Server Error";
    public const TOO_MANY_REQUESTS = "Too Many Requests";
    public const MISSING_DATA = "Missing Data";
    public const MISSING_PARAMETER = "Missing Parameter";
    public const API_IS_DISABLED = "Api is Disabled";
    public const USER_IS_NOT_THE_OWNER = "User is not The Owner";
    public const BUSINESS_IS_NOT_FOUND = "Business is not Found";
    public const BUSINESS_IS_EXPIRED = "Business is Expired";
    public const ID_MUST_BE_ZERO = "Id must be Zero";
    public const ID_MUST_NOT_BE_ZERO = "Id must not be Zero";
    public const OBJECT_IS_NOT_FOUND = "Object is not Found";
    public const MISSING_API_KEY = "Missing Api Key";
    public const PARAMETER_IS_OUT_OF_RANGE = "Parameter is out of Range";
    public const APPLICATION_ERROR = "Application Error";
    public const FREIGHT_CODE_NOT_DEFINED = "کد هزینه حمل و نقل تعریف نشده است";
    public const FREIGHT_PERSON_CODE_NOT_DEFINED = "کد شخص را برای حمل و نقل وارد نمایید";
    public const SAVING_PRODUCTS_IS_DISABLED = "ذخیره اتوماتیک محصولات غیرفعال است";
}
