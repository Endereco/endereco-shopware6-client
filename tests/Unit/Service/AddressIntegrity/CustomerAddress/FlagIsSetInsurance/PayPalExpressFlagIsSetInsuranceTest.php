<?php declare(strict_types=1);

/*
 * This file is part of the Endereco Shopware 6 Client.
 *
 * (c) Endereco UG (haftungsbeschränkt)
 */

namespace Endereco\Shopware6Client\Tests\Unit\Service\AddressIntegrity\CustomerAddress\FlagIsSetInsurance;

use Endereco\Shopware6Client\Entity\CustomerAddress\CustomerAddressExtension;
use Endereco\Shopware6Client\Entity\EnderecoAddressExtension\CustomerAddress\EnderecoCustomerAddressExtensionEntity;
use Endereco\Shopware6Client\Service\AddressIntegrity\CustomerAddress\FlagIsSetInsurance\PayPalExpressFlagIsSetInsurance;
use Endereco\Shopware6Client\Service\ProcessContextService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressEntity;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\RequestStack;

class PayPalExpressFlagIsSetInsuranceTest extends TestCase
{
    /**
     * @param array<string, mixed>|null $customFields
     */
    #[DataProvider('customFieldsProvider')]
    public function testDetectsPayPalExpressCustomerFromCustomFields(?array $customFields, bool $expectedFlag): void
    {
        $customer = new CustomerEntity();
        $customer->setId(Uuid::randomHex());
        $customer->setCustomFields($customFields);

        $searchResult = $this->createStub(EntitySearchResult::class);
        $searchResult->method('first')->willReturn($customer);

        $customerRepository = $this->createStub(EntityRepository::class);
        $customerRepository->method('search')->willReturn($searchResult);

        $addressExtensionRepository = $this->createMock(EntityRepository::class);
        $addressExtensionRepository
            ->expects($expectedFlag ? $this->once() : $this->never())
            ->method('upsert');

        // Outside the storefront, so the CrefoPay session fallback is not consulted.
        $processContext = new ProcessContextService();
        $processContext->setIsStorefront(false);

        $insurance = new PayPalExpressFlagIsSetInsurance(
            $customerRepository,
            $addressExtensionRepository,
            new RequestStack(),
            $processContext
        );

        $addressId = Uuid::randomHex();
        $extension = new EnderecoCustomerAddressExtensionEntity();
        $extension->setAddressId($addressId);
        $extension->setIsPayPalAddress(false);

        $address = new CustomerAddressEntity();
        $address->setId($addressId);
        $address->setCustomerId($customer->getId());
        $address->addExtension(CustomerAddressExtension::ENDERECO_EXTENSION, $extension);

        $insurance->ensure($address, Context::createDefaultContext());

        $this->assertSame($expectedFlag, $extension->isPayPalAddress());
    }

    /**
     * @return array<string, array{0: array<string, mixed>|null, 1: bool}>
     */
    public static function customFieldsProvider(): array
    {
        return [
            'no custom fields' => [null, false],
            'unrelated custom fields' => [['foo' => 'bar'], false],
            'SwagPayPal express' => [['payPalExpressPayerId' => 'ABC123'], true],
            'Shopware Payments PayPal express' => [
                ['spExpress' => 'paypal', 'spExpressPayerId' => '479UK5DHDJE7C'],
                true,
            ],
            'Shopware Payments other express method' => [
                ['spExpress' => 'applepay', 'spExpressPayerId' => 'XYZ'],
                false,
            ],
            'Shopware Payments payer id without method' => [['spExpressPayerId' => 'XYZ'], false],
        ];
    }
}
