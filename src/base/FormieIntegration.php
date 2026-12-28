<?php

namespace esign\formierealsuite\base;

use verbb\formie\base\Crm;

/*
 * `FormieIntegration` is the base class for the installed Formie version. One class can't serve both: Formie 4
 * sends an integration that has Formie 3's `sendPayload()` through its deprecated delivery.
 */
class_alias(
    method_exists(Crm::class, 'fetchConfig') ? Formie4Integration::class : Formie3Integration::class,
    FormieIntegration::class,
);
