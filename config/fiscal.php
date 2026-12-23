<?php

return [
    /*
     * Layout package used to build and validate the XML. PL_009_V4 is the current NFC-e 4.00 layout.
     */
    'schema' => env('FISCAL_SCHEMA', 'PL_009_V4'),

    /*
     * Version text sent in the document so the SEFAZ can identify the issuing software.
     */
    'software_version' => env('FISCAL_SOFTWARE_VERSION', 'CadapioWeb 1.0'),

    /*
     * Seconds between automatic status checks of a document that is waiting for the SEFAZ.
     */
    'retry_seconds' => 30,

    /*
     * After this many failed attempts the system stops trying on its own and waits for a manual query.
     */
    'max_attempts' => 10,
];
