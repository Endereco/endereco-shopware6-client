<?php

declare(strict_types=1);

namespace Endereco\Shopware6Client\Subscriber;

use Endereco\Shopware6Client\Entity\CustomerAddress\CustomerAddressExtension;
use Endereco\Shopware6Client\Entity\EnderecoAddressExtension\CustomerAddress\EnderecoCustomerAddressExtensionCollection;
use Endereco\Shopware6Client\Entity\EnderecoAddressExtension\EnderecoBaseAddressExtensionEntity;
use Endereco\Shopware6Client\Service\AddressCheck\AddressCheckPayloadBuilderInterface;
use Endereco\Shopware6Client\Service\AddressCheck\CountryCodeFetcherInterface;
use Endereco\Shopware6Client\Service\AddressIntegrity\CustomerAddressIntegrityInsuranceInterface;
use Endereco\Shopware6Client\Service\EnderecoService;
use Endereco\Shopware6Client\Service\PluginStatusService;
use Endereco\Shopware6Client\Service\PredictionSerializer;
use Endereco\Shopware6Client\Service\ProcessContextService;
use Endereco\Shopware6Client\Service\SessionManagementService;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressCollection;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerEvents;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityLoadedEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\Event\DataMappingEvent;
use Shopware\Core\Framework\Validation\BuildValidationEvent;
use Shopware\Core\Framework\Validation\DataBag\DataBag;
use Shopware\Core\System\Country\Aggregate\CountryState\CountryStateCollection;
use Shopware\Core\System\Country\CountryCollection;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Controller\StorefrontController;
use Shopware\Storefront\Event\StorefrontRenderEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Optional;
use Shopware\Core\Content\ImportExport\Event\ImportExportBeforeImportRecordEvent;
use Shopware\Core\Content\ImportExport\Event\ImportExportAfterImportRecordEvent;
use Shopware\Core\Content\ImportExport\Event\ImportExportExceptionImportRecordEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Checkout\Customer\CustomerDefinition;

class CustomerAddressSubscriber implements EventSubscriberInterface
{
    /**
     * Routes on which the address integrity insurances are relevant. On all other routes
     * (e.g. category or product pages) the customer's addresses are loaded by the
     * sales channel context as well, but the insurance results are not needed there.
     *
     * Relevant are pages that render an existing address in a form or in the correction modal,
     * and the routes saving such a form: if saving fails validation, the stored accountable
     * sessions are closed at the end of the insurance run (see ensureAddressesIntegrity()).
     */
    private const INSURANCE_RELEVANT_ROUTES = [
        'frontend.checkout.confirm.page',
        'frontend.account.address.edit.page',
        'frontend.account.address.edit.save',
        'frontend.account.address.create',
        'frontend.account.addressmanager',
    ];

    /**
     * Constraint rejecting HTML in customer name and address fields. Available since Shopware 6.7.16.0.
     */
    private const NO_HTML_CONSTRAINT_CLASS = 'Shopware\Core\Framework\Validation\Constraint\NoHtml';

    protected SystemConfigService $systemConfigService;

    protected EnderecoService $enderecoService;

    protected SessionManagementService $sessionManagementService;

    /** @var EntityRepository<CustomerCollection>  */
    protected EntityRepository $customerRepository;

    /** @var EntityRepository<CustomerAddressCollection>  */
    protected EntityRepository $customerAddressRepository;

    /** @var EntityRepository<EnderecoCustomerAddressExtensionCollection>  */
    protected EntityRepository $enderecoAddressExtensionRepository;

    /** @var EntityRepository<CountryCollection>  */
    protected EntityRepository $countryRepository;

    /** @var EntityRepository<CountryStateCollection>  */
    protected EntityRepository $countryStateRepository;

    protected CountryCodeFetcherInterface $countryCodeFetcher;

    private CustomerAddressIntegrityInsuranceInterface $customerAddressIntegrityInsurance;

    protected RequestStack $requestStack;

    protected PluginStatusService $pluginStatusService;

    private AddressCheckPayloadBuilderInterface $addressCheckPayloadBuilder;

    private ProcessContextService $processContext;
    private PredictionSerializer $predictionSerializer;

    /**
     * @param EntityRepository<CustomerCollection> $customerRepository
     * @param EntityRepository<CustomerAddressCollection> $customerAddressRepository
     * @param EntityRepository<EnderecoCustomerAddressExtensionCollection> $enderecoAddressExtensionRepository
     * @param EntityRepository<CountryCollection> $countryRepository
     * @param EntityRepository<CountryStateCollection> $countryStateRepository
     */
    public function __construct(
        ProcessContextService $processContext,
        AddressCheckPayloadBuilderInterface $addressCheckPayloadBuilder,
        SystemConfigService $systemConfigService,
        EnderecoService $enderecoService,
        SessionManagementService $sessionManagementService,
        EntityRepository $customerRepository,
        EntityRepository $customerAddressRepository,
        EntityRepository $enderecoAddressExtensionRepository,
        EntityRepository $countryRepository,
        EntityRepository $countryStateRepository,
        CountryCodeFetcherInterface $countryCodeFetcher,
        CustomerAddressIntegrityInsuranceInterface $customerAddressIntegrityInsurance,
        RequestStack $requestStack,
        PluginStatusService $pluginStatusService,
        PredictionSerializer $predictionSerializer
    ) {
        $this->processContext = $processContext;
        $this->addressCheckPayloadBuilder = $addressCheckPayloadBuilder;
        $this->enderecoService = $enderecoService;
        $this->sessionManagementService = $sessionManagementService;
        $this->systemConfigService = $systemConfigService;
        $this->customerRepository = $customerRepository;
        $this->customerAddressRepository = $customerAddressRepository;
        $this->enderecoAddressExtensionRepository = $enderecoAddressExtensionRepository;
        $this->countryRepository = $countryRepository;
        $this->countryStateRepository = $countryStateRepository;
        $this->countryCodeFetcher = $countryCodeFetcher;
        $this->customerAddressIntegrityInsurance = $customerAddressIntegrityInsurance;
        $this->requestStack = $requestStack;
        $this->pluginStatusService = $pluginStatusService;
        $this->predictionSerializer = $predictionSerializer;
    }

    /**
     * Provides an array of events this subscriber wants to listen to.
     *
     * The method returns an array where the keys are event names and the values are method names of this class.
     * The methods linked to these events contain specific logic to run during those events.
     * The purpose of these events range from loading addresses, validating form submissions,
     * manipulating address data before writing to the database, and performing actions after the address is written.
     *
     * @return array<string, array<array<string>|string|int>> The array of subscribed events.
     */
    public static function getSubscribedEvents(): array
    {
        // Add this to your events array
        $storefrontEvents = [
            KernelEvents::CONTROLLER => ['markStorefrontContext', 1000], // High priority to ensure it runs early
        ];

        // This event is triggered when the address is loaded from the database.
        // You can add logic to ensure certain data in the address are properly set.
        $loadAddressEvents = [
            CustomerEvents::CUSTOMER_ADDRESS_LOADED_EVENT => ['ensureAddressesIntegrity'],
        ];

        // These events are called when a new or existing address form is submitted.
        // At this point, you can perform server-side validation.
        // Currently, we only check if street name and house number are set, if the split street feature is active.
        // We also save some accountable session id's for later accounting, if there are any.
        $formValidationEvents = [
            'framework.validation.address.create' => [
                ['modifyValidationConstraints'],['saveAccountableSessionForLater']
            ],
            'framework.validation.address.update' => [
                ['modifyValidationConstraints'],['saveAccountableSessionForLater']
            ]
        ];

        // These events are used to extend the data that are used when an address is written.
        // This is a place to manipulate the data before the address entity is written.
        // Priority was set to -1000 to ensure endereco hopefully runs after all other listeners.
        $beforeAddressWritingEvents = [
            CustomerEvents::MAPPING_ADDRESS_CREATE => ['addMissingDataToAddressMapping', -1000],
            CustomerEvents::MAPPING_REGISTER_ADDRESS_BILLING => ['addMissingDataToAddressMapping', -1000],
            CustomerEvents::MAPPING_REGISTER_ADDRESS_SHIPPING => ['addMissingDataToAddressMapping', -1000],
        ];

        // This event is used after the address has been written to the database.
        // This is generally a place to close the session regarding this address.
        $afterAddressWritingEvents = [
            CustomerEvents::CUSTOMER_ADDRESS_WRITTEN_EVENT => ['closeStoredSessions']
        ];

        // These three events are used to recognize a running import to optionally deactivate checks.
        $importExportEvents = [
            ImportExportBeforeImportRecordEvent::class => ['onBeforeImportRecord'],
            ImportExportAfterImportRecordEvent::class => ['onAfterImportRecord'],
            ImportExportExceptionImportRecordEvent::class => ['onImportFailed'],
        ];

        // Merge all the events into a single array and return
        return array_merge(
            $loadAddressEvents,
            $formValidationEvents,
            $beforeAddressWritingEvents,
            $afterAddressWritingEvents,
            $importExportEvents,
            $storefrontEvents
        );
    }

    /**
     * Marks the process as storefront process, which is important to skip some insurance strategies.
     *
     * @param ControllerEvent $event
     * @return void
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function markStorefrontContext(ControllerEvent $event): void
    {
        // Only act on the main request
        if (!$event->isMainRequest()) {
            return;
        }

        $controller = $event->getController();

        if (is_array($controller) && $controller[0] instanceof StorefrontController) {
            $this->processContext->setIsStorefront(true);
        } else {
            $this->processContext->setIsStorefront(false);
        }
    }

    /**
     * Handles the event before an import record is processed.
     *
     * This method is triggered before each record is imported during an import process.
     * It sets the internal `isImport` flag to true, indicating that an import operation
     * is currently in progress. This flag can be used elsewhere in the class to modify
     * behavior specific to import operations.
     *
     * @param ImportExportBeforeImportRecordEvent $event The event object containing information
     *                                                   about the import process.
     * @return void
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function onBeforeImportRecord(ImportExportBeforeImportRecordEvent $event): void
    {
        $this->enderecoService->isImport = true;
    }

    /**
     * Handles the event after an import record has been processed.
     *
     * This method is triggered after each record has been imported during an import process.
     * It resets the internal `isImport` flag to `false`, indicating the completion of the import operation
     * for the current record.
     *
     * @param ImportExportAfterImportRecordEvent $event The event object containing the result of the import process.
     *
     * @return void
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function onAfterImportRecord(ImportExportAfterImportRecordEvent $event): void
    {
        $this->enderecoService->isImport = false;
    }

    /**
     * Handles the event when an import record fails to process.
     *
     * This method is triggered when an exception occurs during the import of a record.
     * It resets the internal `isImport` flag to `false`, indicating that the import operation
     * for the current record has failed and any special handling for import operations should be turned off.
     *
     * @param ImportExportExceptionImportRecordEvent $event The event object containing information
     *                                                      about the import exception.
     * @return void
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function onImportFailed(ImportExportExceptionImportRecordEvent $event): void
    {
        $this->enderecoService->isImport = false;
    }

    /**
     * Ensures the integrity of all addresses loaded in the event.
     *
     * The function loops through all entities loaded in the event and performs certain operations if the entity
     * is an instance of CustomerAddressEntity. For each address entity, it ensures the address extension exists,
     * ensures the street is split, and checks if the existing customer address check or the PayPal checkout address
     * check is required. If either is required, it ensures the address status is set. After looping through all
     * address entities, it closes all stored sessions.
     *
     * @param EntityLoadedEvent<CustomerAddressEntity> $event The event that was triggered when entities were loaded.
     * @return void
     */
    public function ensureAddressesIntegrity(EntityLoadedEvent $event): void
    {
        if ($this->sessionManagementService->isProcessingInsurances) {
            return;
        }

        if (!$this->isInsuranceRelevantRoute()) {
            return;
        }

        $context = $event->getContext();

        // Retrieve the sales channel ID and check if Endereco service is active for the channel
        $salesChannelId = $this->enderecoService->fetchSalesChannelId($context);
        if (is_null($salesChannelId) || !$this->enderecoService->isEnderecoPluginActive($salesChannelId)) {
            return;
        }

        // Loop through all entities loaded in the event
        $this->sessionManagementService->setIsProcessingInsurances(true);
        foreach ($event->getEntities() as $entity) {
            // Skip the entity if it's not a CustomerAddressEntity
            if (!$entity instanceof CustomerAddressEntity) {
                continue;
            }

            $this->customerAddressIntegrityInsurance->ensure($entity, $context);
        }

        $this->sessionManagementService->setIsProcessingInsurances(false);

        // Close all stored sessions after checking all addresses
        $this->enderecoService->closeStoredSessions($context, $salesChannelId);
    }

    /**
     * Checks if the route of the main request is one where the address integrity insurances are relevant.
     *
     * Processes without a request (e.g. CLI commands or message queue workers) are always relevant.
     * The main request is used on purpose, so ESI sub requests (e.g. header and footer) are
     * judged by the page they belong to.
     *
     * @return bool
     */
    private function isInsuranceRelevantRoute(): bool
    {
        $mainRequest = $this->requestStack->getMainRequest();
        if (!$mainRequest instanceof Request) {
            return true;
        }

        $route = $mainRequest->attributes->get('_route');
        if (!is_string($route)) {
            return true;
        }

        return in_array($route, self::INSURANCE_RELEVANT_ROUTES, true);
    }

    /**
     * Modifies form validation rules during a BuildValidationEvent.
     *
     * This method checks if the street splitting feature is enabled for the given sales channel.
     * If the feature is enabled, it adds the NotBlank() validation rule to 'enderecoStreet' and 'enderecoHousenumber',
     * and sets the 'street' field as Optional(), keeping only the core's NoHtml rule on it.
     * On Shopware versions that provide the NoHtml constraint (6.7.16+), it is added to both split fields.
     * This is because when street splitting is enabled, the address input form replaces the 'street' field
     * with 'enderecoStreet' and 'enderecoHousenumber'. Therefore, we need to ensure that these fields are filled,
     * while disabling the validation for the original 'street' field so that the form can be submitted.
     *
     * @param BuildValidationEvent $event The event that triggers form validation.
     * @return void
     */
    public function modifyValidationConstraints(BuildValidationEvent $event): void
    {
        // Break execution if AcrisSeparateStreetCS plugin is active
        if ($this->pluginStatusService->isAcrisStreetActive()) {
            return;
        }

        // Fetch context and sales channel ID
        $context = $event->getContext();
        $salesChannelId = $this->enderecoService->fetchSalesChannelId($context);

        // Break execution if there is no sales channel id.
        if (is_null($salesChannelId)) {
            return;
        }

        $formData = $event->getData();

        // Check if the street splitting feature is enabled for the sales channel
        if ($this->isStreetSplittingFieldsValidationNeeded($formData)) {
            // Fetch the form definition
            $definition = $event->getDefinition();

            /* Check if 'pickwareDhlAddressRadioGroup' is present and 'regular'
               to ensure compatibility with template changes by PickwareDhl */
            $pickwareDhlAddressRadioGroupData = array_values(
                $event->getData()->only('pickwareDhlAddressRadioGroup')
            );
            if (
                count($pickwareDhlAddressRadioGroupData) !== 0 &&
                $pickwareDhlAddressRadioGroupData[0] !== 'regular'
            ) {
                // Disable required-validation in case of PickwareDhl functionality use
                $definition->add('enderecoStreet', new Optional());
                $definition->add('enderecoHousenumber', new Optional());
            } else {
                // If street splitting is enabled, add NotBlank validation rule
                // to 'enderecoStreet' and 'enderecoHousenumber'
                $definition->add('enderecoStreet', new NotBlank());
                $definition->add('enderecoHousenumber', new NotBlank());
            }

            // Since Shopware 6.7.16 the core rejects HTML in address fields. The split fields
            // replace 'street' in the form, so they need the same rule to show the error there.
            foreach (['enderecoStreet', 'enderecoHousenumber'] as $fieldName) {
                $noHtmlConstraint = $this->createConstraintIfAvailable(
                    self::NO_HTML_CONSTRAINT_CLASS,
                    'VIOLATION::CONTAINS_HTML_ERROR'
                );
                if ($noHtmlConstraint !== null) {
                    $definition->add($fieldName, $noHtmlConstraint);
                }
            }

            // And set the 'street' field as optional since it is replaced in the frontend form
            // set() removes all rules, so the core's NoHtml rule (Shopware 6.7.16+) is passed again.
            $noHtmlStreetConstraints = array_filter(
                $definition->getProperties()['street'] ?? [],
                static fn (Constraint $constraint): bool => is_a($constraint, self::NO_HTML_CONSTRAINT_CLASS)
            );
            $definition->set('street', new Optional(), ...$noHtmlStreetConstraints);
        }
    }

    /**
     * Creates a constraint whose class only exists in some Shopware versions.
     *
     * @param string $className Fully qualified class name of the constraint.
     * @param string $message The violation message passed to the constraint.
     * @return Constraint|null The constraint, or null if the class does not exist in this Shopware version.
     */
    private function createConstraintIfAvailable(string $className, string $message): ?Constraint
    {
        if (!class_exists($className)) {
            return null;
        }

        $constraint = new $className(message: $message);

        return $constraint instanceof Constraint ? $constraint : null;
    }

    /**
     * Checks if street splitting fields validation is needed based on the contents of the DataBag.
     *
     * The function checks if the given DataBag contains a 'billingAddress' or a 'shippingAddress'.
     * If 'billingAddress' is present, it will use it. If not, it checks for 'shippingAddress' and uses it.
     * Lastly, it checks if 'enderecoStreet' is present in the chosen address and returns this information as a boolean.
     *
     * @param DataBag $address The data bag object containing address information.
     *
     * @return bool Returns true if 'enderecoStreet' exists in the chosen address, false otherwise.
     *              Also returns false if the chosen address is not a data bag at all.
     */
    private function isStreetSplittingFieldsValidationNeeded(DataBag $address): bool
    {
        if ($address->has('billingAddress')) {
            $address = $address->get('billingAddress');
        } elseif ($address->has('shippingAddress')) {
            $address = $address->get('shippingAddress');
        }

        // The submitted value is not guaranteed to be a data bag, since the store-api accepts arbitrary payloads.
        if (!$address instanceof DataBag) {
            return false;
        }

        return $address->has('enderecoStreet');
    }

    /**
     * Handles the creation of a data mapping.
     *
     * This method ensures the correct format and content of an address during the creation of a data mapping.
     * It takes into account whether the street splitting feature is enabled and provides default values where needed.
     * The function also handles addresses coming from PayPal Express Checkout and sets appropriate flags.
     *
     * @param DataMappingEvent $event The data mapping event instance.
     * @return void
     */
    public function addMissingDataToAddressMapping(DataMappingEvent $event): void
    {
        // Get context and SalesChannel ID for current operation
        $context = $event->getContext();
        $salesChannelId = $this->enderecoService->fetchSalesChannelId($context);

        if (is_null($salesChannelId)) {
            return;
        }

        $input = $event->getInput();
        $output = $event->getOutput();

        if (is_null($input->get('amsPredictions'))) {
            $predictions = [];
        } else {
            $predictions = $this->predictionSerializer->decode($input->get('amsPredictions'));
        }

        // Initialize extensions array if it does not exist or is not an array, to avoid
        // errors when adding endereco extension data.
        if (!isset($output['extensions']) || !is_array($output['extensions'])) {
            $output['extensions'] = [];
        }

        $enderecoStreet = (string)$input->get('enderecoStreet', '');
        $enderecoHouseNumber = (string)$input->get('enderecoHousenumber', '');

        if ($this->pluginStatusService->isAcrisStreetActive()) {
            $acrisHouseNumber = (string)$input->get('houseNumber', '');
            if ($acrisHouseNumber !== '') {
                $enderecoStreet = (string)$input->get('street', '');
                $enderecoHouseNumber = $acrisHouseNumber;
                $output['street'] = ''; // will be rebuild by syncStreet
            }
        }

        // Add relevant endereco data.
        $output['extensions'][CustomerAddressExtension::ENDERECO_EXTENSION] = [
            'street' => $enderecoStreet,
            'houseNumber' => $enderecoHouseNumber,
            'amsStatus' => $input->get('amsStatus') ?? EnderecoBaseAddressExtensionEntity::AMS_STATUS_NOT_CHECKED,
            'amsTimestamp' => (int) $input->get('amsTimestamp', 0),
            'amsPredictions' => $predictions
        ];

        // Make sure the default street and endereco street name and house number are synchronized.
        $this->enderecoService->syncStreet($output, $context, $salesChannelId);

        // Calculate payload. Pass the pre-split fields so the builder can skip its own
        // street splitter (see AddressCheckPayloadBuilder::extractSplitAddressFromArray).
        $payloadBody = $this->addressCheckPayloadBuilder->buildFromArray(
            [
                'countryId' => $output['countryId'],
                'countryStateId' => $output['countryStateId'] ?? null,
                'zipcode' => $output['zipcode'],
                'city' => $output['city'],
                'street' => $output['street'],
                'additionalAddressLine1' => $output['additionalAddressLine1'] ?? null,
                'additionalAddressLine2' => $output['additionalAddressLine2'] ?? null,
                'enderecoStreet' => $enderecoStreet,
                'enderecoHousenumber' => $enderecoHouseNumber,
            ],
            $context
        );
        $output['extensions'][CustomerAddressExtension::ENDERECO_EXTENSION]['amsRequestPayload']
            = $payloadBody->toJSON();

        if ($this->isSubmittedAmsStatusOutdated($input, $output, $context)) {
            $output['extensions'][CustomerAddressExtension::ENDERECO_EXTENSION]['amsStatus']
                = EnderecoBaseAddressExtensionEntity::AMS_STATUS_NOT_CHECKED;
            $output['extensions'][CustomerAddressExtension::ENDERECO_EXTENSION]['amsTimestamp'] = 0;
            $output['extensions'][CustomerAddressExtension::ENDERECO_EXTENSION]['amsPredictions'] = [];
        }

        // Update the output data in the event
        $event->setOutput($output);
    }

    /**
     * Checks whether the submitted address check result is outdated because the address was changed without
     * a new check.
     *
     * The storefront address form carries the stored amsStatus and amsTimestamp as hidden fields. If the customer
     * changes the address before the Endereco JS-SDK has finished its initialization, the stored values are
     * submitted unchanged together with the changed address. A new check in the frontend always sets a new
     * timestamp, so a status and timestamp equal to the stored ones combined with a changed request payload means
     * the status refers to the old address.
     *
     * @param DataBag $input The submitted address data.
     * @param array<string, mixed> $output The mapped address data including the freshly built request payload.
     * @param Context $context The context.
     *
     * @return bool True if the submitted status must not be trusted.
     */
    private function isSubmittedAmsStatusOutdated(DataBag $input, array $output, Context $context): bool
    {
        $submittedExtension = $output['extensions'][CustomerAddressExtension::ENDERECO_EXTENSION];
        if ($submittedExtension['amsStatus'] === EnderecoBaseAddressExtensionEntity::AMS_STATUS_NOT_CHECKED) {
            return false;
        }

        $addressId = $this->resolveSubmittedAddressId($input);
        if ($addressId === null) {
            return false;
        }

        $storedExtension = $this->enderecoAddressExtensionRepository->search(
            new Criteria([$addressId]),
            $context
        )->first();

        if (!$storedExtension instanceof EnderecoBaseAddressExtensionEntity) {
            return false;
        }

        $isStoredCheckResult = $submittedExtension['amsStatus'] === $storedExtension->getAmsStatus()
            && $submittedExtension['amsTimestamp'] === $storedExtension->getAmsTimestamp();

        if (!$isStoredCheckResult) {
            // The frontend checked the address anew, the submitted result belongs to the submitted address.
            return false;
        }

        return $submittedExtension['amsRequestPayload'] !== $storedExtension->getAmsRequestPayload();
    }

    /**
     * Resolves the id of the address that is being updated.
     *
     * @param DataBag $input The submitted address data.
     *
     * @return string|null The address id or null if a new address is created.
     */
    private function resolveSubmittedAddressId(DataBag $input): ?string
    {
        $addressId = $input->get('id');

        if (!is_string($addressId) || !Uuid::isValid($addressId)) {
            return null;
        }

        return $addressId;
    }

    /**
     * If validation fails for some reason and the user is returned to the original form, then the session id for
     * endereco service is generated a new. Is the second submit successsfull, then the first session id is lost.
     * With this method we try to save the session id (if its relevant), so we can do doaccounting later.
     * Delayed doaccounting can be also used for other serverside checks, that dont rely on $_POST variable.
     *
     * We don't send doAccounting at this point. It will actually happen after the address is saved.
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     *
     * @param BuildValidationEvent $event
     * @return void
     */
    public function saveAccountableSessionForLater(BuildValidationEvent $event)
    {
        $request = $this->requestStack->getCurrentRequest();
        if (!$request instanceof Request) {
            return;
        }

        if ($request->getRealMethod() === 'POST') {
            // Look for accountable session id's in $_POST
            $accountableSessionIds = $this->enderecoService->findAccountableSessionIds($request->getPayload()->all());

            // Save them to session variable, if any found.
            if (!empty($accountableSessionIds)) {
                $this->enderecoService->addAccountableSessionIdsToStorage($accountableSessionIds);
            }
        }
    }

    /**
     * Handles closing of stored sessions upon an entity write event.
     *
     * This method is triggered by an EntityWrittenEvent and fetches the event's context.
     * It then uses the Endereco service to close any stored sessions within that context.
     *
     * @param EntityWrittenEvent $event The event that triggers this method.
     *
     * @return void
     */
    public function closeStoredSessions(EntityWrittenEvent $event): void
    {
        // Fetch the context in which this event was triggered
        $context = $event->getContext();

        // Get id of the sales channel.
        $salesChannelId = $this->enderecoService->fetchSalesChannelId($context);

        // Break if there is no sales channel id.
        if (is_null($salesChannelId)) {
            return;
        }

        // Close sessions.
        $this->enderecoService->closeStoredSessions($context, $salesChannelId);
    }
}
