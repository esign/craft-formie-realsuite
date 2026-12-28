<?php

namespace esign\formierealsuite\integrations\crm;

use Craft;
use craft\helpers\App;
use GuzzleHttp\Client;
use Throwable;

use verbb\formie\attributes\FormIntegrationSetting;
use verbb\formie\attributes\Sensitive;
use verbb\formie\base\Crm;
use verbb\formie\base\FormInterface;
use verbb\formie\base\Integration;
use verbb\formie\elements\Submission;
use verbb\formie\helpers\ArrayHelper;
use verbb\formie\helpers\SchemaHelper;
use verbb\formie\models\IntegrationConfig;
use verbb\formie\models\IntegrationField;
use verbb\formie\models\IntegrationResult;

class Realsuite extends Crm
{
    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return Craft::t('formie', 'Realsuite');
    }

    // Properties
    // =========================================================================

    public const BASE_URL = 'https://sitesync.realsuite.be/';

    private const LEAD_TYPES = [
        'leadDetail' => ['label' => 'Lead Detail', 'endpoint' => 'leads/detail'],
        'leadEstimate' => ['label' => 'Lead Estimate', 'endpoint' => 'leads/estimate'],
        'leadInfo' => ['label' => 'Lead Info', 'endpoint' => 'leads/info'],
        'leadSearchProfile' => ['label' => 'Lead Search Profile', 'endpoint' => 'leads/search-profile'],
    ];

    #[Sensitive]
    public ?string $apiKey = null;

    #[FormIntegrationSetting]
    public bool $mapToLeadDetail = false;
    #[FormIntegrationSetting]
    public ?array $leadDetailFieldMapping = null;

    #[FormIntegrationSetting]
    public bool $mapToLeadEstimate = false;
    #[FormIntegrationSetting]
    public ?array $leadEstimateFieldMapping = null;

    #[FormIntegrationSetting]
    public bool $mapToLeadInfo = false;
    #[FormIntegrationSetting]
    public ?array $leadInfoFieldMapping = null;

    #[FormIntegrationSetting]
    public bool $mapToLeadSearchProfile = false;
    #[FormIntegrationSetting]
    public ?array $leadSearchProfileFieldMapping = null;

    // Public Methods
    // =========================================================================

    public function getIconUrl(): string
    {
        return Craft::$app->getAssetManager()->getPublishedUrl('@esign/formierealsuite/assets/icon.png', true);
    }

    public function getDescription(): string
    {
        return Craft::t('formie', 'Manage your {name} leads by providing important information on their conversion on your site.', ['name' => static::displayName()]);
    }

    public function getSettingsHtml(): ?string
    {
        $variables = $this->getSettingsHtmlVariables();

        return Craft::$app->getView()->renderTemplate('formie-realsuite/integrations/crm/realsuite/_plugin-settings', $variables);
    }

    public function fetchConfig(): IntegrationConfig
    {
        return new IntegrationConfig($this->_getLeadFields());
    }

    public function fetchConnection(): bool
    {
        try {
            $this->request('GET', 'status');
        } catch (Throwable $e) {
            Integration::apiError($this, $e);

            return false;
        }

        return true;
    }

    // Protected Methods
    // =========================================================================

    protected function defineClient(): Client
    {
        return Craft::createGuzzleClient([
            'base_uri' => self::BASE_URL,
            'headers' => [
                'Api-Key' => App::parseEnv($this->apiKey),
            ],
        ]);
    }

    protected function executePayload(Submission $submission): IntegrationResult
    {
        $this->beginPayloadDelivery($submission);

        try {
            // The fields are fixed, so values are always converted to the types the API expects, also
            // when no one has refreshed the integration's settings in the control panel yet
            $leadFields = $this->_getLeadFields();

            foreach (self::LEAD_TYPES as $leadType => ['endpoint' => $endpoint]) {
                if (!$this->{'mapTo' . ucfirst($leadType)}) {
                    continue;
                }

                $values = $this->getFieldMappingValues($submission, $this->{$leadType . 'FieldMapping'}, $leadFields[$leadType]);
                $payload = $leadType === 'leadSearchProfile'
                    ? $this->_prepLeadSearchProfilePayload($values)
                    : self::_withoutEmptyValues($values);

                if ($this->deliverPayload($submission, $endpoint, $payload) === false) {
                    return $this->resultForPayload(true);
                }
            }
        } catch (Throwable $e) {
            Integration::apiError($this, $e);

            return $this->resultForPayload(false);
        }

        return $this->resultForPayload(true);
    }

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['apiKey'], 'required'];

        foreach ($this->_getLeadFields() as $leadType => $fields) {
            $rules[] = [
                [$leadType . 'FieldMapping'],
                'validateFieldMapping',
                'params' => $fields,
                'when' => fn($model) => $model->enabled && $model->{'mapTo' . ucfirst($leadType)},
                'on' => [Integration::SCENARIO_FORM],
                'skipOnEmpty' => false,
            ];
        }

        return $rules;
    }

    protected function defineFormSettingsSchema(FormInterface $form): array
    {
        $schema = parent::defineFormSettingsSchema($form);

        foreach (self::LEAD_TYPES as $leadType => ['label' => $label]) {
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

    // Private Methods
    // =========================================================================

    /**
     * @return array<string, IntegrationField[]>
     */
    private function _getLeadFields(): array
    {
        $booleanOptions = [
            ['label' => Craft::t('formie', 'Yes'), 'value' => true],
            ['label' => Craft::t('formie', 'No'), 'value' => false],
        ];

        return [
            'leadDetail' => $this->_getLeadDetailFields($booleanOptions),
            'leadEstimate' => $this->_getLeadEstimateFields($booleanOptions),
            'leadInfo' => $this->_getLeadInfoFields($booleanOptions),
            'leadSearchProfile' => $this->_getLeadSearchProfileFields($booleanOptions),
        ];
    }

    private static function _withoutEmptyValues(array $values): array
    {
        return array_filter($values, static fn($value) => $value !== null && $value !== '' && $value !== []);
    }

    /**
     * A single text field can hold several values, e.g. "9000, 9030" for the zipcodes.
     */
    private static function _splitValues(?array $values): array
    {
        $values = explode(',', implode(',', $values ?? []));

        return array_values(array_filter(array_map('trim', $values), static fn(string $value) => $value !== ''));
    }

    private function _getBaseContactFields(array $booleanOptions): array
    {
        return [
            new IntegrationField([
                'handle' => 'officeId',
                'name' => Craft::t('formie', 'Office ID'),
                'type' => IntegrationField::TYPE_NUMBER,
            ]),
            new IntegrationField([
                'handle' => 'firstName',
                'name' => Craft::t('formie', 'First Name'),
                'type' => IntegrationField::TYPE_STRING,
            ]),
            new IntegrationField([
                'handle' => 'lastName',
                'name' => Craft::t('formie', 'Last Name'),
                'required' => true,
                'type' => IntegrationField::TYPE_STRING,
            ]),
            new IntegrationField([
                'handle' => 'emailAddress',
                'name' => Craft::t('formie', 'Email Address'),
                'type' => IntegrationField::TYPE_STRING,
            ]),
            new IntegrationField([
                'handle' => 'phoneNumber',
                'name' => Craft::t('formie', 'Phone Number'),
                'type' => IntegrationField::TYPE_STRING,
            ]),
            new IntegrationField([
                'handle' => 'languageId',
                'name' => Craft::t('formie', 'Language ID'),
                'type' => IntegrationField::TYPE_STRING,
            ]),
            new IntegrationField([
                'handle' => 'isOwner',
                'name' => Craft::t('formie', 'Is Owner'),
                'type' => IntegrationField::TYPE_BOOLEAN,
                'options' => [
                    'label' => Craft::t('formie', 'Options'),
                    'options' => $booleanOptions,
                ],
            ]),
        ];
    }

    private function _getLeadDetailFields(array $booleanOptions): array
    {
        return array_merge(
            [
                new IntegrationField([
                    'handle' => 'officeId',
                    'name' => Craft::t('formie', 'Office ID'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
                new IntegrationField([
                    'handle' => 'publicationId',
                    'name' => Craft::t('formie', 'Publication ID'),
                    'required' => true,
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
                new IntegrationField([
                    'handle' => 'firstName',
                    'name' => Craft::t('formie', 'First Name'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'lastName',
                    'name' => Craft::t('formie', 'Last Name'),
                    'required' => true,
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'emailAddress',
                    'name' => Craft::t('formie', 'Email Address'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'phoneNumber',
                    'name' => Craft::t('formie', 'Phone Number'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'info',
                    'name' => Craft::t('formie', 'Info'),
                    'required' => true,
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'languageId',
                    'name' => Craft::t('formie', 'Language ID'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'isOwner',
                    'name' => Craft::t('formie', 'Is Owner'),
                    'type' => IntegrationField::TYPE_BOOLEAN,
                    'options' => [
                        'label' => Craft::t('formie', 'Options'),
                        'options' => $booleanOptions,
                    ],
                ]),
            ]
        );
    }

    private function _getLeadEstimateFields(array $booleanOptions): array
    {
        return array_merge(
            $this->_getBaseContactFields($booleanOptions),
            [
                new IntegrationField([
                    'handle' => 'info',
                    'name' => Craft::t('formie', 'Info'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'street',
                    'name' => Craft::t('formie', 'Street'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'houseNumber',
                    'name' => Craft::t('formie', 'House Number'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
                new IntegrationField([
                    'handle' => 'houseNumberExtension',
                    'name' => Craft::t('formie', 'House Number Extension'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'mailBox',
                    'name' => Craft::t('formie', 'Mail Box'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'zipcode',
                    'name' => Craft::t('formie', 'Zipcode'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'city',
                    'name' => Craft::t('formie', 'City'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'country',
                    'name' => Craft::t('formie', 'Country'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'estateCategory',
                    'name' => Craft::t('formie', 'Estate Category'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'estateSort',
                    'name' => Craft::t('formie', 'Estate Sort'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'estateGenre',
                    'name' => Craft::t('formie', 'Estate Genre'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'estateTransactionType',
                    'name' => Craft::t('formie', 'Estate Transaction Type'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
            ]
        );
    }

    private function _getLeadInfoFields(array $booleanOptions): array
    {
        return array_merge(
            $this->_getBaseContactFields($booleanOptions),
            [
                new IntegrationField([
                    'handle' => 'info',
                    'name' => Craft::t('formie', 'Info'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
            ]
        );
    }

    private function _getLeadSearchProfileFields(array $booleanOptions): array
    {
        return array_merge(
            $this->_getBaseContactFields($booleanOptions),
            [
                new IntegrationField([
                    'handle' => 'info',
                    'name' => Craft::t('formie', 'Info'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),

                // Search Profile — top-level fields
                new IntegrationField([
                    'handle' => 'spProfileName',
                    'name' => Craft::t('formie', 'Search Profile: Name'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'spCategory',
                    'name' => Craft::t('formie', 'Search Profile: Category'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'spSorts',
                    'name' => Craft::t('formie', 'Search Profile: Sorts'),
                    'type' => IntegrationField::TYPE_ARRAY,
                ]),
                new IntegrationField([
                    'handle' => 'spGenres',
                    'name' => Craft::t('formie', 'Search Profile: Genres'),
                    'type' => IntegrationField::TYPE_ARRAY,
                ]),
                new IntegrationField([
                    'handle' => 'spCharacterisations',
                    'name' => Craft::t('formie', 'Search Profile: Characterisations'),
                    'type' => IntegrationField::TYPE_ARRAY,
                ]),
                new IntegrationField([
                    'handle' => 'spTransactionType',
                    'name' => Craft::t('formie', 'Search Profile: Transaction Type'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'spPriceFrom',
                    'name' => Craft::t('formie', 'Search Profile: Price From'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'spPriceTo',
                    'name' => Craft::t('formie', 'Search Profile: Price To'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'spCountry',
                    'name' => Craft::t('formie', 'Search Profile: Country'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'spCity',
                    'name' => Craft::t('formie', 'Search Profile: City'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'spZipcodes',
                    'name' => Craft::t('formie', 'Search Profile: Zipcodes'),
                    'type' => IntegrationField::TYPE_ARRAY,
                ]),

                // Search Profile — Residential Fields
                new IntegrationField([
                    'handle' => 'rfNumberOfBedrooms',
                    'name' => Craft::t('formie', 'Residential: Number of Bedrooms'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
                new IntegrationField([
                    'handle' => 'rfNumberOfBathrooms',
                    'name' => Craft::t('formie', 'Residential: Number of Bathrooms'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
                new IntegrationField([
                    'handle' => 'rfLandAreaFrom',
                    'name' => Craft::t('formie', 'Residential: Land Area From'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'rfLandAreaTo',
                    'name' => Craft::t('formie', 'Residential: Land Area To'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'rfBuiltAreaFrom',
                    'name' => Craft::t('formie', 'Residential: Built Area From'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'rfBuiltAreaTo',
                    'name' => Craft::t('formie', 'Residential: Built Area To'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'rfHabitableAreaFrom',
                    'name' => Craft::t('formie', 'Residential: Habitable Area From'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'rfHabitableAreaTo',
                    'name' => Craft::t('formie', 'Residential: Habitable Area To'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'rfHasGarage',
                    'name' => Craft::t('formie', 'Residential: Has Garage'),
                    'type' => IntegrationField::TYPE_BOOLEAN,
                    'options' => [
                        'label' => Craft::t('formie', 'Options'),
                        'options' => $booleanOptions,
                    ],
                ]),
                new IntegrationField([
                    'handle' => 'rfHasGarden',
                    'name' => Craft::t('formie', 'Residential: Has Garden'),
                    'type' => IntegrationField::TYPE_BOOLEAN,
                    'options' => [
                        'label' => Craft::t('formie', 'Options'),
                        'options' => $booleanOptions,
                    ],
                ]),
                new IntegrationField([
                    'handle' => 'rfHasTerrace',
                    'name' => Craft::t('formie', 'Residential: Has Terrace'),
                    'type' => IntegrationField::TYPE_BOOLEAN,
                    'options' => [
                        'label' => Craft::t('formie', 'Options'),
                        'options' => $booleanOptions,
                    ],
                ]),
                new IntegrationField([
                    'handle' => 'rfHasElevator',
                    'name' => Craft::t('formie', 'Residential: Has Elevator'),
                    'type' => IntegrationField::TYPE_BOOLEAN,
                    'options' => [
                        'label' => Craft::t('formie', 'Options'),
                        'options' => $booleanOptions,
                    ],
                ]),
                new IntegrationField([
                    'handle' => 'rfHasParking',
                    'name' => Craft::t('formie', 'Residential: Has Parking'),
                    'type' => IntegrationField::TYPE_BOOLEAN,
                    'options' => [
                        'label' => Craft::t('formie', 'Options'),
                        'options' => $booleanOptions,
                    ],
                ]),
                new IntegrationField([
                    'handle' => 'rfNumberOfParkingPlaces',
                    'name' => Craft::t('formie', 'Residential: Number of Parking Places'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
                new IntegrationField([
                    'handle' => 'rfNumberOfGaragePlaces',
                    'name' => Craft::t('formie', 'Residential: Number of Garage Places'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
                new IntegrationField([
                    'handle' => 'rfCapacityFrom',
                    'name' => Craft::t('formie', 'Residential: Capacity From'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'rfCapacityTo',
                    'name' => Craft::t('formie', 'Residential: Capacity To'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'rfConstructionYearFrom',
                    'name' => Craft::t('formie', 'Residential: Construction Year From'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
                new IntegrationField([
                    'handle' => 'rfConstructionYearTo',
                    'name' => Craft::t('formie', 'Residential: Construction Year To'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
                new IntegrationField([
                    'handle' => 'rfRenovationYearFrom',
                    'name' => Craft::t('formie', 'Residential: Renovation Year From'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
                new IntegrationField([
                    'handle' => 'rfRenovationYearTo',
                    'name' => Craft::t('formie', 'Residential: Renovation Year To'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
                new IntegrationField([
                    'handle' => 'rfIsFurnished',
                    'name' => Craft::t('formie', 'Residential: Is Furnished'),
                    'type' => IntegrationField::TYPE_BOOLEAN,
                    'options' => [
                        'label' => Craft::t('formie', 'Options'),
                        'options' => $booleanOptions,
                    ],
                ]),
                new IntegrationField([
                    'handle' => 'rfEnergyClassLabel',
                    'name' => Craft::t('formie', 'Residential: Energy Class Label'),
                    'type' => IntegrationField::TYPE_STRING,
                ]),
                new IntegrationField([
                    'handle' => 'rfEnergyClassValueFrom',
                    'name' => Craft::t('formie', 'Residential: Energy Class Value From'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
                new IntegrationField([
                    'handle' => 'rfEnergyClassValueTo',
                    'name' => Craft::t('formie', 'Residential: Energy Class Value To'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),

                // Search Profile — Professional Fields
                new IntegrationField([
                    'handle' => 'pfOfficeFrom',
                    'name' => Craft::t('formie', 'Professional: Office From'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'pfOfficeTo',
                    'name' => Craft::t('formie', 'Professional: Office To'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'pfStorageFrom',
                    'name' => Craft::t('formie', 'Professional: Storage From'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'pfStorageTo',
                    'name' => Craft::t('formie', 'Professional: Storage To'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'pfCateringFrom',
                    'name' => Craft::t('formie', 'Professional: Catering From'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'pfCateringTo',
                    'name' => Craft::t('formie', 'Professional: Catering To'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'pfRetailFrom',
                    'name' => Craft::t('formie', 'Professional: Retail From'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'pfRetailTo',
                    'name' => Craft::t('formie', 'Professional: Retail To'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'pfIndustryHallFrom',
                    'name' => Craft::t('formie', 'Professional: Industry Hall From'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'pfIndustryHallTo',
                    'name' => Craft::t('formie', 'Professional: Industry Hall To'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'pfLandFrom',
                    'name' => Craft::t('formie', 'Professional: Land From'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'pfLandTo',
                    'name' => Craft::t('formie', 'Professional: Land To'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'pfTerrainFrom',
                    'name' => Craft::t('formie', 'Professional: Terrain From'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'pfTerrainTo',
                    'name' => Craft::t('formie', 'Professional: Terrain To'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'pfParking',
                    'name' => Craft::t('formie', 'Professional: Parking'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
                new IntegrationField([
                    'handle' => 'pfParkingArea',
                    'name' => Craft::t('formie', 'Professional: Parking Area'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'pfMaxHeight',
                    'name' => Craft::t('formie', 'Professional: Max Height'),
                    'type' => IntegrationField::TYPE_FLOAT,
                ]),
                new IntegrationField([
                    'handle' => 'pfHasLoadingDocks',
                    'name' => Craft::t('formie', 'Professional: Has Loading Docks'),
                    'type' => IntegrationField::TYPE_BOOLEAN,
                    'options' => [
                        'label' => Craft::t('formie', 'Options'),
                        'options' => $booleanOptions,
                    ],
                ]),
                new IntegrationField([
                    'handle' => 'pfSeatingCapacityInsideFrom',
                    'name' => Craft::t('formie', 'Professional: Seating Capacity Inside From'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
                new IntegrationField([
                    'handle' => 'pfSeatingCapacityInsideTo',
                    'name' => Craft::t('formie', 'Professional: Seating Capacity Inside To'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
                new IntegrationField([
                    'handle' => 'pfSeatingCapacityOutsideFrom',
                    'name' => Craft::t('formie', 'Professional: Seating Capacity Outside From'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
                new IntegrationField([
                    'handle' => 'pfSeatingCapacityOutsideTo',
                    'name' => Craft::t('formie', 'Professional: Seating Capacity Outside To'),
                    'type' => IntegrationField::TYPE_NUMBER,
                ]),
            ]
        );
    }

    private function _prepLeadSearchProfilePayload(array $values): array
    {
        $residentialFields = self::_withoutEmptyValues([
            'numberOfBedrooms' => ArrayHelper::remove($values, 'rfNumberOfBedrooms'),
            'numberOfBathrooms' => ArrayHelper::remove($values, 'rfNumberOfBathrooms'),
            'landAreaFrom' => ArrayHelper::remove($values, 'rfLandAreaFrom'),
            'landAreaTo' => ArrayHelper::remove($values, 'rfLandAreaTo'),
            'builtAreaFrom' => ArrayHelper::remove($values, 'rfBuiltAreaFrom'),
            'builtAreaTo' => ArrayHelper::remove($values, 'rfBuiltAreaTo'),
            'habitableAreaFrom' => ArrayHelper::remove($values, 'rfHabitableAreaFrom'),
            'habitableAreaTo' => ArrayHelper::remove($values, 'rfHabitableAreaTo'),
            'hasGarage' => ArrayHelper::remove($values, 'rfHasGarage'),
            'hasGarden' => ArrayHelper::remove($values, 'rfHasGarden'),
            'hasTerrace' => ArrayHelper::remove($values, 'rfHasTerrace'),
            'hasElevator' => ArrayHelper::remove($values, 'rfHasElevator'),
            'hasParking' => ArrayHelper::remove($values, 'rfHasParking'),
            'numberOfParkingPlaces' => ArrayHelper::remove($values, 'rfNumberOfParkingPlaces'),
            'numberOfGaragePlaces' => ArrayHelper::remove($values, 'rfNumberOfGaragePlaces'),
            'capacityFrom' => ArrayHelper::remove($values, 'rfCapacityFrom'),
            'capacityTo' => ArrayHelper::remove($values, 'rfCapacityTo'),
            'constructionYearFrom' => ArrayHelper::remove($values, 'rfConstructionYearFrom'),
            'constructionYearTo' => ArrayHelper::remove($values, 'rfConstructionYearTo'),
            'renovationYearFrom' => ArrayHelper::remove($values, 'rfRenovationYearFrom'),
            'renovationYearTo' => ArrayHelper::remove($values, 'rfRenovationYearTo'),
            'isFurnished' => ArrayHelper::remove($values, 'rfIsFurnished'),
            'energyClassLabel' => ArrayHelper::remove($values, 'rfEnergyClassLabel'),
            'energyClassValueFrom' => ArrayHelper::remove($values, 'rfEnergyClassValueFrom'),
            'energyClassValueTo' => ArrayHelper::remove($values, 'rfEnergyClassValueTo'),
        ]);

        $professionalFields = self::_withoutEmptyValues([
            'officeFrom' => ArrayHelper::remove($values, 'pfOfficeFrom'),
            'officeTo' => ArrayHelper::remove($values, 'pfOfficeTo'),
            'storageFrom' => ArrayHelper::remove($values, 'pfStorageFrom'),
            'storageTo' => ArrayHelper::remove($values, 'pfStorageTo'),
            'cateringFrom' => ArrayHelper::remove($values, 'pfCateringFrom'),
            'cateringTo' => ArrayHelper::remove($values, 'pfCateringTo'),
            'retailFrom' => ArrayHelper::remove($values, 'pfRetailFrom'),
            'retailTo' => ArrayHelper::remove($values, 'pfRetailTo'),
            'industryHallFrom' => ArrayHelper::remove($values, 'pfIndustryHallFrom'),
            'industryHallTo' => ArrayHelper::remove($values, 'pfIndustryHallTo'),
            'landFrom' => ArrayHelper::remove($values, 'pfLandFrom'),
            'landTo' => ArrayHelper::remove($values, 'pfLandTo'),
            'terrainFrom' => ArrayHelper::remove($values, 'pfTerrainFrom'),
            'terrainTo' => ArrayHelper::remove($values, 'pfTerrainTo'),
            'parking' => ArrayHelper::remove($values, 'pfParking'),
            'parkingArea' => ArrayHelper::remove($values, 'pfParkingArea'),
            'maxHeight' => ArrayHelper::remove($values, 'pfMaxHeight'),
            'hasLoadingDocks' => ArrayHelper::remove($values, 'pfHasLoadingDocks'),
            'seatingCapacityInsideFrom' => ArrayHelper::remove($values, 'pfSeatingCapacityInsideFrom'),
            'seatingCapacityInsideTo' => ArrayHelper::remove($values, 'pfSeatingCapacityInsideTo'),
            'seatingCapacityOutsideFrom' => ArrayHelper::remove($values, 'pfSeatingCapacityOutsideFrom'),
            'seatingCapacityOutsideTo' => ArrayHelper::remove($values, 'pfSeatingCapacityOutsideTo'),
        ]);

        $searchProfile = self::_withoutEmptyValues([
            'profileName' => ArrayHelper::remove($values, 'spProfileName'),
            'category' => ArrayHelper::remove($values, 'spCategory'),
            'sorts' => self::_splitValues(ArrayHelper::remove($values, 'spSorts')),
            'genres' => self::_splitValues(ArrayHelper::remove($values, 'spGenres')),
            'characterisations' => self::_splitValues(ArrayHelper::remove($values, 'spCharacterisations')),
            'transactionType' => ArrayHelper::remove($values, 'spTransactionType'),
            'priceFrom' => ArrayHelper::remove($values, 'spPriceFrom'),
            'priceTo' => ArrayHelper::remove($values, 'spPriceTo'),
            'country' => ArrayHelper::remove($values, 'spCountry'),
            'city' => ArrayHelper::remove($values, 'spCity'),
            'zipcodes' => self::_splitValues(ArrayHelper::remove($values, 'spZipcodes')),
            'residentialFields' => $residentialFields ?: null,
            'professionalFields' => $professionalFields ?: null,
        ]);

        $payload = self::_withoutEmptyValues($values);

        if ($searchProfile) {
            $payload['searchProfile'] = $searchProfile;
        }

        return $payload;
    }
}
