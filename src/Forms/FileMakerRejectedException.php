<?php

namespace FileMakerForms\Forms;

use RuntimeException;

defined('ABSPATH') || exit;

class FileMakerRejectedException extends RuntimeException
{
    private string $fileMakerCode;

    public function __construct(string $fileMakerCode, string $message = 'FileMaker rejected the submission.') 
    {
        parent::__construct($message);
        $this->fileMakerCode = $fileMakerCode;
    }

    public function fileMakerCode(): string
    {
        return $this->fileMakerCode;
    }
}