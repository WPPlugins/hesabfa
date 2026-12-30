<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfa_Item
{
    public int $Id;
    public string $Code;
    public string $Name;
    public int $ItemType;

    public string $Unit;
    public string $SubUnit;
    public float $ConversionFactor;

    public string $Barcode;
    public float $Stock;

    public float $BuyPrice;
    public float $SellPrice;

    public string $PurchasesTitle;
    public string $SalesTitle;

    public int $NodeId;
    public string $NodeName;
    public string $NodeFamily;
    public string $Tag;
    public string $Description;
    public string $ProductCode;

    public bool $Active;

    public string $TaxId;
    public string $TaxUnit;

    public float $ReorderPoint;
    public int $LeadTime;
    public float $MinimumOrder;

    public array $PriceList;
}
