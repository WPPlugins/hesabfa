<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfa_Contact
{
    public int $Id;
    public string $Code;
    public string $Name;
    public string $Company;
    public int $ContactType;
    public string $NationalCode;
    public string $EconomicCode;
    public string $RegistrationNumber;
    public string $Title;
    public string $FirstName;
    public string $LastName;
    public string $Email;
    public string $Address;
    public string $Country;
    public string $City;
    public string $State;
    public string $PostalCode;
    public string $Phone;
    public string $Fax;
    public string $Mobile;
    public string $ContactEmail;
    public string $Website;
    public string $Note;

    public bool $IsShareHolder;
    public bool $IsCustomer;
    public bool $IsVendor;
    public bool $IsEmployee;

    public float $SharePercent;
    public float $Liability;
    public float $Credits;
    public float $ContactCredit;

    public int $HesabfaKey;
    public int $NodeId;
    public string $NodeName;
    public string $NodeFamily = "";
    public string $Tag;

    public bool $Active;
    public int $TaxType;

    public ?string $BirthDate;
    public ?string $WeddingDate;
    public ?string $MembershipDate;

    public string $BranchCode;
}
