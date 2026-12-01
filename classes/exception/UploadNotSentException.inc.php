<?php

import('plugins.generic.dataverse.classes.exception.DataverseException');

class UploadNotSentException extends DataverseException
{
    /** @var string */
    private $fileName;

    public function __construct(string $fileName, DataverseException $previous)
    {
        parent::__construct($previous->getMessage(), $previous->getCode(), $previous);
        $this->fileName = $fileName;
    }

    public function getFileName(): string
    {
        return $this->fileName;
    }
}
