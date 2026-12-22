<?php

namespace Endereco\Shopware6Client\Service\AddressIntegrity\CustomerAddress\FlagIsSetInsurance;

use Endereco\Shopware6Client\Compatibility\CrefoPay\CrefoPaySessionKeys;
use Endereco\Shopware6Client\Compatibility\ShopwarePayments\ShopwarePaymentsCustomFields;
use Endereco\Shopware6Client\Entity\CustomerAddress\CustomerAddressExtension;
use Endereco\Shopware6Client\Entity\EnderecoAddressExtension\CustomerAddress\EnderecoCustomerAddressExtensionCollection;
use Endereco\Shopware6Client\Entity\EnderecoAddressExtension\CustomerAddress\EnderecoCustomerAddressExtensionEntity;
use Endereco\Shopware6Client\Service\AddressIntegrity\CustomerAddress\IntegrityInsurance;
use Endereco\Shopware6Client\Service\ProcessContextService;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Insurance class to handle PayPal Express address flag setting
 */
final class PayPalExpressFlagIsSetInsurance implements IntegrityInsurance
{
    /** @var EntityRepository<CustomerCollection>  */
    private EntityRepository $customerRepository;

    /** @var EntityRepository<EnderecoCustomerAddressExtensionCollection>  */
    private EntityRepository $addressExtensionRepository;
    private RequestStack $requestStack;

    private ProcessContextService $processContext;

    /**
     * @param EntityRepository<CustomerCollection> $customerRepository Repository to fetch customer data
     * @param EntityRepository<EnderecoCustomerAddressExtensionCollection> $addressExtensionRepository Repository to
     *        manage address extension data
     * @param RequestStack $requestStack
     * @param ProcessContextService $processContext
     */
    public function __construct(
        EntityRepository $customerRepository,
        EntityRepository $addressExtensionRepository,
        RequestStack $requestStack,
        ProcessContextService $processContext
    ) {
        $this->customerRepository = $customerRepository;
        $this->addressExtensionRepository = $addressExtensionRepository;
        $this->requestStack = $requestStack;
        $this->processContext = $processContext;
    }

    /**
     * Get the priority for this insurance
     *
     * @return int Priority value
     */
    public static function getPriority(): int
    {
        return -5;
    }

    /**
     * Ensures the PayPal Express flag is properly set for the given address
     *
     * @param CustomerAddressEntity $addressEntity The address entity to process
     * @param Context $context The Shopware context
     * @throws \RuntimeException When address extension is not set
     */
    public function ensure(CustomerAddressEntity $addressEntity, Context $context): void
    {
        $addressExtension = $addressEntity->getExtension(CustomerAddressExtension::ENDERECO_EXTENSION);

        if (!$addressExtension instanceof EnderecoCustomerAddressExtensionEntity) {
            throw new \RuntimeException('The address extension should be set at this point');
        }

        if ($addressExtension->isPayPalAddress()) {
            return; //PayPal flag latched, never reset to false
        }

        $customer = $this->getCustomer($addressEntity->getCustomerId(), $context);
        $flagValue = $this->checkIfFromPayPal($customer);
        if ($addressExtension->isPayPalAddress() !== $flagValue) {
            $this->persistFlagValue($addressExtension, $flagValue, $context);
        }
        $this->setFlagInExtension($addressExtension, $flagValue);
    }

    /**
     * Retrieves customer entity by ID
     *
     * @param string $customerId The customer ID
     * @param Context $context The Shopware context
     * @return CustomerEntity
     * @throws \RuntimeException When customer not found
     */
    private function getCustomer(string $customerId, Context $context): CustomerEntity
    {
        $customer = $this->customerRepository->search(new Criteria([$customerId]), $context)->first();
        if (!$customer instanceof CustomerEntity) {
            throw new \RuntimeException('Customer not found');
        }
        return $customer;
    }

    /**
     * Checks if customer has been created through a PayPal Express checkout
     * (SwagPayPal, Shopware Payments or CrefoPay).
     *
     * @param CustomerEntity $customer The customer entity to check
     * @return bool True if the customer originates from a PayPal Express checkout
     */
    private function checkIfFromPayPal(CustomerEntity $customer): bool
    {
        /** @var array<string, mixed>|null $customerCustomFields */
        $customerCustomFields = $customer->getCustomFields();
        if (isset($customerCustomFields['payPalExpressPayerId'])) {
            return true;
        }

        $shopwarePaymentsExpressMethod =
            $customerCustomFields[ShopwarePaymentsCustomFields::EXPRESS_PAYMENT_METHOD] ?? null;
        if ($shopwarePaymentsExpressMethod === ShopwarePaymentsCustomFields::EXPRESS_PAYMENT_METHOD_PAYPAL) {
            return true;
        }

        if (!$this->processContext->isStorefront()) {
            return false;
        }

        if ($this->requestStack->getMainRequest() === null) {
            return false; //CrefoPay-Session check not possible without Main Request
        }

        $session = $this->requestStack->getMainRequest()->getSession();
        return $session->has(CrefoPaySessionKeys::PAYPAL_EXPRESS_TRANSACTION);
    }

    /**
     * Persists the PayPal Express flag value to the database
     *
     * @param EnderecoCustomerAddressExtensionEntity $addressExtension The address extension entity
     * @param bool $flagValue The flag value to persist
     * @param Context $context The Shopware context
     */
    private function persistFlagValue(
        EnderecoCustomerAddressExtensionEntity $addressExtension,
        bool $flagValue,
        Context $context
    ): void {
        $this->addressExtensionRepository->upsert(
            [
                [
                    'addressId' => $addressExtension->getAddressId(),
                    'isPayPalAddress' => $flagValue
                ]
            ],
            $context
        );
    }

    /**
     * Sets the PayPal Express Checkout flag in the extension entity
     *
     * @param EnderecoCustomerAddressExtensionEntity $addressExtension The address extension entity
     * @param bool $value The flag value to set
     */
    private function setFlagInExtension(EnderecoCustomerAddressExtensionEntity $addressExtension, bool $value): void
    {
        $addressExtension->setIsPayPalAddress($value);
    }
}
