<?php

namespace esign\formierealsuite\base;

use Craft;
use verbb\formie\base\Crm;
use verbb\formie\elements\Submission;
use verbb\formie\models\IntegrationField;
use verbb\formie\models\IntegrationFormSettings;

/**
 * The methods Formie 3 calls on an integration.
 */
abstract class Formie3Integration extends Crm
{
    protected const SKIP_EMPTY_MAPPINGS = true;

    /**
     * @return array<string, IntegrationField[]>
     */
    abstract protected function getLeadFields(): array;

    abstract protected function deliverLeads(Submission $submission): bool;

    public function getFormSettingsHtml($form): string
    {
        $variables = $this->getFormSettingsHtmlVariables($form);

        return Craft::$app->getView()->renderTemplate('formie-realsuite/integrations/crm/realsuite/_form-settings', $variables);
    }

    public function fetchFormSettings(): IntegrationFormSettings
    {
        return new IntegrationFormSettings($this->getLeadFields());
    }

    public function sendPayload(Submission $submission): bool
    {
        return $this->deliverLeads($submission);
    }
}
