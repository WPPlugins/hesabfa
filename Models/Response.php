<?php

if (!defined('ABSPATH')) {
    exit;
}

class hesabfa_Response
{
    public bool $Success;
    public string $Message;
    public bool $UseJobMethod;
    public string $RedirectUrl;
    public int $UpdateCount;
    public int $TotalBatch;
    public int $Total;
    public int $Batch;
    public ?string $JobGuid = null;
    public bool $JobPending = false;
    public bool $JobInactive = false;
    public int $RetryAfter = 0;
    public int $JobPercent = 0;
    public int $JobItemCount = 0;
    public function __construct(
        bool $Success = false,
        string $Message = '',
        bool $UseJobMethod = false,
        string $RedirectUrl = '',
        int $UpdateCount = 0,
        int $TotalBatch = 0,
        int $Total = 0,
        int $Batch = 0
    ) {
        $this->Success = $Success;
        $this->Message = $Message;
        $this->UseJobMethod = $UseJobMethod;
        $this->RedirectUrl = $RedirectUrl;
        $this->UpdateCount = $UpdateCount;
        $this->TotalBatch = $TotalBatch;
        $this->Total = $Total;
        $this->Batch = $Batch;
    }
}
