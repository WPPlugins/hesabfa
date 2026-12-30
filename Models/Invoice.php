<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfa_Invoice
{
    public int $Id;
    public string $Number;
    public string $Reference = "";
    public string $Date;
    public string $DueDate;

    public string $ContactCode;
    public hesabfa_Contact $Contact;
    public string $ContactTitle;

    public float $Sum;
    public float $Payable;
    public float $Paid;
    public float $Rest;

    public float $Freight;
    public string $FreightPersonCode;
    public string $FreightPersonName;

    public string $Note;

    public bool $Sent;
    public bool $Returned;

    public int $InvoiceType;
    public int $Status;

    public array $InvoiceItems;

    public string $Tag;

    public int $WarehouseReceiptStatus;

    public string $Project;

    public string $SalesmanCode;
    public float $SalesmanPercent;

    public array $Others;

    public string $Currency;
    public float $CurrencyRate;

    public string $TaxId;
    public float $Profit;
}

class hesabfa_InvoiceItem
{
    public int $Id;
    public int $RowNumber;

    public string $Description;

    public string $Notes;

    public ?string $ItemCode;
    public ?hesabfa_Item $Item;

    public float $Quantity;
    public string $Unit;
    public float $UnitPrice;

    public float $Sum;
    public float $Discount;
    public float $Tax;
    public float $TotalAmount;

    public array $SerialNumbers;
}

class hesabfa_InvoicePayment
{
    public int $number;
    public string $date;
    public string $amount;
    public string $transactionNumber = "-";
    public string $Description = "";
    public float $transactionFee = 0;
    public int $bankCode;
    public int $cashCode;
    public int $pettyCashCode;
    public int $accountPath;
    public string $AccountPath;
    public int $type = 0;
}
