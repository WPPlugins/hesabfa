<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfa_WarehouseReceipt
{
    public string $WarehouseCode;
    public string $InvoiceNumber;
    public string $InvoiceType;
    public string $Date;
    public string $Project;
    public bool $Receiving;

    public array $Items;
}
