<?php

namespace APP\plugins\generic\dataverse\classes\components\forms;

use APP\core\Application;
use APP\plugins\generic\dataverse\classes\DataverseMetadata;
use APP\plugins\generic\dataverse\classes\exception\DataverseException;
use APP\plugins\generic\dataverse\dataverseAPI\DataverseClient;
use PKP\components\forms\FieldControlledVocab;
use PKP\components\forms\FieldRichTextarea;
use PKP\components\forms\FieldSelect;
use PKP\components\forms\FieldText;
use PKP\components\forms\FieldTextarea;
use PKP\components\forms\FormComponent;
use PKP\facades\Locale;

class DatasetMetadataForm extends FormComponent
{
    public function __construct($action, $method, $dataset, $page)
    {
        $this->id = 'datasetMetadata';
        $this->action = $action;
        $this->method = $method;
        $this->locales = $this->mapCurrentLocale();

        $dataverseMetadata = new DataverseMetadata();
        $datasetMetadata = $this->getDatasetMetadata($dataset);
        $dataverseLicenses = $dataverseMetadata->getDataverseLicenses();

        if ($page == 'submission') {
            if (empty($datasetMetadata['license'])) {
                $datasetMetadata['license'] = $dataverseMetadata->getDefaultLicense();
            }

            if (empty($datasetMetadata['relationType'])) {
                $datasetMetadata['relationType'] = DataverseMetadata::DEFAULT_RELATION_TYPE;
            }
        }

        if ($page == 'workflow') {
            $this->addField(new FieldText('datasetTitle', [
                'label' => __('plugins.generic.dataverse.metadataForm.title'),
                'isRequired' => true,
                'value' => $datasetMetadata['title'],
                'size' => 'large',
            ]))
                ->addField(new FieldRichTextarea('datasetDescription', [
                    'label' => __('plugins.generic.dataverse.metadataForm.description'),
                    'isRequired' => true,
                    'toolbar' => 'bold italic superscript subscript | link | blockquote bullist numlist | image | code',
                    'plugins' => ['link', 'lists', 'image', 'code'],
                    'value' => $datasetMetadata['description']
                ]))
                ->addField(new FieldControlledVocab('datasetKeywords', [
                    'label' => __('plugins.generic.dataverse.metadataForm.keyword'),
                    'tooltip' => __('manager.setup.metadata.keywords.description'),
                    'apiUrl' => $this->getVocabSuggestionUrlBase(),
                    'isMultilingual' => true,
                    'locales' => $this->locales,
                    'value' => $datasetMetadata['keywords']
                ]));
        }

        $this->addField(new FieldSelect('datasetLanguage', [
            'label' => __('plugins.generic.dataverse.metadataForm.language.label'),
            'description' => ($page == 'submission' ? __('plugins.generic.dataverse.metadataForm.language.description') : ''),
            'isRequired' => true,
            'options' => $this->getAvailableLanguages(),
            'value' => $datasetMetadata['language'],
        ]))
            ->addField(new FieldSelect('datasetSubject', [
                'label' => __('plugins.generic.dataverse.metadataForm.subject.label'),
                'description' => ($page == 'submission' ? __('plugins.generic.dataverse.metadataForm.subject.description') : ''),
                'isRequired' => true,
                'options' => $dataverseMetadata->getDataverseSubjects(),
                'value' => $datasetMetadata['subject'],
            ]))
            ->addField(new FieldSelect('datasetLicense', [
                'label' => __('plugins.generic.dataverse.metadataForm.license.label'),
                'description' => ($page == 'submission' ? __('plugins.generic.dataverse.metadataForm.license.description') : ''),
                'isRequired' => true,
                'options' => $this->mapLicensesForDisplay($dataverseLicenses),
                'value' => $datasetMetadata['license'],
            ]))
            ->addField(new FieldSelect('datasetRelationType', [
                'label' => __('plugins.generic.dataverse.metadataForm.relationType.label'),
                'description' => ($page == 'submission' ? __('plugins.generic.dataverse.metadataForm.relationType.description') : ''),
                'isRequired' => true,
                'options' => $dataverseMetadata->getDataverseRelationTypes(),
                'value' => $datasetMetadata['relationType'],
            ]));

        try {
            $flattenedFields = $this->getFlattenedRequiredMetadataFields();
            foreach ($flattenedFields as $field) {
                $this->addMetadataField($field, $dataset);
            }
        } catch (DataverseException $e) {
            error_log('Error getting required metadata fields: ' . $e->getMessage());
        }
    }

    private function addMetadataField($field, $dataset): void
    {
        $fieldName = 'dataset' . ucfirst($field['name']);
        if ($this->getField($fieldName)) {
            return;
        }

        $fieldType = $this->getFieldType($field);

        $fieldConfig = $this->buildFieldConfig($field, $dataset);

        $this->addField(new $fieldType($fieldName, $fieldConfig));
    }

    private function buildFieldConfig($field, $dataset): array
    {
        $config = [
            'label' => $field['displayName'],
            'description' => $field['description'],
            'isRequired' => $field['isRequired'],
            'value' => isset($dataset) ? $dataset->getData($field['name']) : ''
        ];

        if (!empty($field['isControlledVocabulary'])) {
            $config['options'] = $this->mapControlledVocabularyOptions($field['controlledVocabularyValues']);
        } elseif ($field['type'] === 'DATE' && $this->fitsDateInput($config['value'])) {
            $config['inputType'] = 'date';
        }

        return $config;
    }

    private function fitsDateInput($value): bool
    {
        return empty($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value) === 1;
    }

    private function mapControlledVocabularyOptions(array $values): array
    {
        return array_map(
            fn ($value) => ['label' => $value, 'value' => $value],
            $values
        );
    }

    private function getFieldType($field): string
    {
        if (!empty($field['isControlledVocabulary'])) {
            return FieldSelect::class;
        }

        $fieldTypes = [
            'TEXT' => FieldText::class,
            'EMAIL' => FieldText::class,
            'DATE' => FieldText::class,
            'URL' => FieldText::class,
            'TEXTBOX' => FieldTextarea::class
        ];

        return $fieldTypes[$field['type']] ?? FieldText::class;
    }

    private function getDatasetMetadata($dataset)
    {
        if (is_null($dataset)) {
            return [
                'title' => '',
                'description' => '',
                'keywords' => [Locale::getLocale() => []],
                'language' => '',
                'subject' => '',
                'license' => '',
                'relationType' => ''
            ];
        }

        $mappedKeywords = (array) $dataset->getKeywords() ?? [];
        $mappedKeywords = [Locale::getLocale() => $mappedKeywords];

        return [
            'title' => $dataset->getTitle(),
            'description' => $dataset->getDescription(),
            'keywords' => $mappedKeywords,
            'language' => $dataset->getLanguage(),
            'subject' => $dataset->getSubject(),
            'license' => $dataset->getLicense(),
            'relationType' => $dataset->getRelatedPublication()?->getRelationType()
        ];
    }

    private function getVocabSuggestionUrlBase()
    {
        $request = Application::get()->getRequest();
        $contextPath = $request->getContext()->getPath();
        return $request->getDispatcher()->url($request, Application::ROUTE_API, $contextPath, 'vocabs', null, null, ['vocab' => 'submissionKeyword']);
    }

    private function getAvailableLanguages(): array
    {
        $context = Application::get()->getRequest()->getContext();
        $availableLanguages = [];

        foreach ($context->getSupportedSubmissionLocales() as $locale) {
            $languageName = \Locale::getDisplayLanguage($locale, 'en');
            $availableLanguages[] = ['key' => $languageName, 'label' => $languageName];
        }

        return $availableLanguages;
    }

    private function mapCurrentLocale(): array
    {
        $localeKey = Locale::getLocale();
        $localeNames = array_map(
            fn ($localeMetadata) => $localeMetadata->getDisplayName(),
            Locale::getLocales()
        );

        return [
            ['key' => $localeKey, 'label' => $localeNames[$localeKey]]
        ];
    }

    private function mapLicensesForDisplay(array $licenses): array
    {
        $mappedLicenses = [];
        foreach ($licenses as $license) {
            $mappedLicenses[] = ['label' => $license['name'], 'value' => $license['name']];
        }
        return $mappedLicenses;
    }

    public function getConfig()
    {
        $config = parent::getConfig();
        $config['primaryLocale'] = Locale::getLocale();

        return $config;
    }

    private function getFlattenedRequiredMetadataFields(): array
    {
        $dataverseClient = new DataverseClient();
        $dataverseCollectionActions = $dataverseClient->getDataverseCollectionActions();
        $requiredMetadata = $dataverseCollectionActions->getRequiredMetadata();

        return $dataverseCollectionActions->getFlattenedFields($requiredMetadata);
    }
}
