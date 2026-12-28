<?php

namespace esign\formierealsuite\base;

use Craft;
use verbb\formie\base\Crm;
use verbb\formie\base\FormInterface;
use verbb\formie\elements\Submission;
use verbb\formie\helpers\SchemaHelper;
use verbb\formie\models\IntegrationConfig;
use verbb\formie\models\IntegrationField;
use verbb\formie\models\IntegrationResult;

/**
 * The methods Formie 4 calls on an integration.
 */
abstract class Formie4Integration extends Crm
{
    protected const SKIP_EMPTY_MAPPINGS = false;

    /**
     * @return array<string, string>
     */
    abstract protected function getLeadLabels(): array;

    /**
     * @return array<string, IntegrationField[]>
     */
    abstract protected function getLeadFields(): array;

    abstract protected function deliverLeads(Submission $submission): bool;

    public function fetchConfig(): IntegrationConfig
    {
        return new IntegrationConfig($this->getLeadFields());
    }

    protected function executePayload(Submission $submission): IntegrationResult
    {
        $this->beginPayloadDelivery($submission);

        return $this->resultForPayload($this->deliverLeads($submission));
    }

    protected function defineFormSettingsSchema(FormInterface $form): array
    {
        $schema = parent::defineFormSettingsSchema($form);

        foreach ($this->getLeadLabels() as $leadType => $label) {
            $toggle = 'mapTo' . ucfirst($leadType);

            $schema[] = SchemaHelper::lightswitchField([
                'name' => $toggle,
                'label' => Craft::t('formie', 'Map to {name}', ['name' => $label]),
                'instructions' => Craft::t('formie', 'Whether to map form data to {name} {label}.', [
                    'name' => static::displayName(),
                    'label' => $label,
                ]),
            ]);
            $schema[] = $this->createFieldMappingField([
                'name' => $leadType . 'FieldMapping',
                'if' => $toggle,
                'dataLabel' => $label,
                'dataKey' => $leadType,
            ]);
        }

        return $schema;
    }
}
