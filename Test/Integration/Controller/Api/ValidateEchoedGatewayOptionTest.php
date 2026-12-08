<?php
/**
 * Copyright © Kustom AB
 *
 * For the full copyright and license information, please view the NOTICE
 * and LICENSE files that were distributed with this source code.
 */
declare(strict_types=1);

namespace Klarna\Kss\Test\Integration\Controller\Api;

use Klarna\Backend\Model\Api\Rest\Service\Ordermanagement;
use Klarna\Base\Model\OrderFactory as KlarnaOrderFactory;
use Klarna\Kco\Model\Api\Rest\Service\Checkout;
use Klarna\Kco\Model\Checkout\Kco\Session as KcoSession;
use Klarna\Kss\Api\ShippingMethodGatewayRepositoryInterface;
use Klarna\Kss\Model\Carrier;
use Klarna\Kss\Model\ShippingMethodGatewayFactory;
use Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Sales\Model\OrderFactory as MagentoOrderFactory;
use Magento\TestFramework\Quote\Model\GetQuoteByReservedOrderId;
use Magento\TestFramework\TestCase\AbstractController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * KUSTOM-125: the shipping option we echo in shipping_options (our own gateway row, no shipping_method) must not
 * switch KSS off when Kustom sends it back as selected_shipping_option.
 *
 * @coversDefaultClass \Klarna\Kss\Plugin\Model\Cart\FullUpdatePlugin
 */
class ValidateEchoedGatewayOptionTest extends AbstractController
{
    private const KID = '123456-1234-1234-1234-1234567890';
    private const TMS_ID = '019f46f5-4769-7b29-bbe9-a2b179d21424';

    /**
     * @var Checkout|MockObject
     */
    private $checkoutMock;

    /**
     * @var Ordermanagement|MockObject
     */
    private $omMock;

    /**
     * @return array
     */
    public static function echoedOptionProvider(): array
    {
        return [
            'A echoed gateway option, guest' => ['echoed', false],
            'A echoed gateway option, logged in' => ['echoed', true],
            'B with shipping_method, guest' => ['kss', false],
            'B with shipping_method, logged in' => ['kss', true],
        ];
    }

    /**
     * @dataProvider echoedOptionProvider
     * @param string $option
     * @param bool $loggedIn
     *
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store payment/klarna_kss/enabled 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('echoedOptionProvider')]
    public function testValidateAndPushKeepKssForSelectedGatewayOption(string $option, bool $loggedIn): void
    {
        $this->prepareQuoteWithGateway($loggedIn);
        $order = $this->buildOrder($this->selectedOption($option));

        $this->dispatchValidate($order);

        static::assertSame(200, $this->getResponse()->getHttpResponseCode(), 'validate must approve');
        static::assertTrue($this->isGatewayRowActive(), 'KSS gateway row must stay active after validate');

        $this->dispatchPush($order);

        static::assertSame(200, $this->getResponse()->getHttpResponseCode(), 'push must create the order');
        $kOrder = $this->_objectManager->create(KlarnaOrderFactory::class)->create()
            ->load(self::KID, 'klarna_order_id');
        static::assertNotEmpty($kOrder->getOrderId(), 'order must exist');
        $magentoOrder = $this->_objectManager->create(MagentoOrderFactory::class)->create()
            ->load($kOrder->getOrderId());
        static::assertEqualsWithDelta(59.0, (float) $magentoOrder->getShippingAmount(), 0.001);
    }

    /**
     * Control: a selected option that is a native Magento rate (not ours) still switches KSS off
     *
     * @dataProvider guestAndCustomerProvider
     * @param bool $loggedIn
     *
     * @magentoAppArea frontend
     * @magentoAppIsolation enabled
     * @magentoDbIsolation enabled
     * @magentoConfigFixture current_store payment/klarna_kco/active 1
     * @magentoConfigFixture current_store payment/klarna_kss/enabled 1
     * @magentoConfigFixture current_store general/region/state_required ''
     * @magentoDataFixture Klarna_Base::Test/Integration/_files/fixtures/quote_setup1_single_simple_product.php
     */
    #[DataProvider('guestAndCustomerProvider')]
    public function testValidateNativeRateDeactivatesGatewayRow(bool $loggedIn): void
    {
        $this->prepareQuoteWithGateway($loggedIn);
        $selected = ['id' => 'flatrate_flatrate', 'name' => 'Flat Rate', 'price' => 500, 'tax_amount' => 0,
            'tax_rate' => 0];

        $this->dispatchValidate($this->buildOrder($selected));

        static::assertFalse($this->isGatewayRowActive(), 'a non-KSS selection must still disable KSS');
    }

    /**
     * @return array
     */
    public static function guestAndCustomerProvider(): array
    {
        return [
            'guest' => [false],
            'logged in' => [true],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!$this->_objectManager->get(ModuleManager::class)->isEnabled('Klarna_Kss')) {
            $this->markTestSkipped('Klarna_Kss is not enabled');
        }
        $this->checkoutMock = $this->createMock(Checkout::class);
        $this->_objectManager->addSharedInstance($this->checkoutMock, Checkout::class);
        $this->omMock = $this->createMock(Ordermanagement::class);
        $this->_objectManager->addSharedInstance($this->omMock, Ordermanagement::class);
    }

    /**
     * @param string $option
     * @return array
     */
    private function selectedOption(string $option): array
    {
        $selected = [
            'id' => self::TMS_ID,
            'name' => Carrier::GATEWAY_KEY,
            'price' => 5900,
            'tax_amount' => 0,
            'tax_rate' => 0,
        ];
        if ($option === 'kss') {
            $selected['name'] = 'DHL Express';
            $selected['shipping_method'] = 'Home';
            $selected['delivery_details'] = [];
        }
        return $selected;
    }

    /**
     * @param bool $loggedIn
     */
    private function prepareQuoteWithGateway(bool $loggedIn): void
    {
        $quote = $this->_objectManager->get(GetQuoteByReservedOrderId::class)->execute('100000001');
        if (!$loggedIn) {
            $quote->setCustomerId(null)->setCustomerIsGuest(true)->setCustomerEmail('guest@example.com');
            $quote->getShippingAddress()->setCustomerAddressId(null);
            $quote->getBillingAddress()->setCustomerAddressId(null);
        } else {
            $address = $this->_objectManager->get(AddressInterfaceFactory::class)->create();
            $address->setCustomerId((int) $quote->getCustomerId())->setFirstname('John')->setLastname('Smith')
                ->setTelephone('3468676')->setPostcode('12345')->setCountryId('US')->setCity('City')
                ->setStreet(['Street'])->setRegionId(12)->setIsDefaultShipping(true)->setIsDefaultBilling(true);
            $saved = $this->_objectManager->get(AddressRepositoryInterface::class)->save($address);
            $quote->getShippingAddress()->setCustomerAddressId((int) $saved->getId());
            $quote->getBillingAddress()->setCustomerAddressId((int) $saved->getId());
        }
        $quote->getShippingAddress()->setShippingMethod(Carrier::GATEWAY_KEY);
        $this->_objectManager->get(CartRepositoryInterface::class)->save($quote);
        $this->_objectManager->get(\Magento\Checkout\Model\Session::class)->replaceQuote($quote);

        $gateway = $this->_objectManager->create(ShippingMethodGatewayFactory::class)->create();
        $gateway->setKlarnaSessionId(self::KID);
        $gateway->setIsActive(true);
        $gateway->setShippingMethodId(self::TMS_ID);
        $gateway->setName('DHL Express');
        $gateway->setShippingAmount(59.00);
        $gateway->setTaxAmount(0);
        $gateway->setTaxRate(0);
        $gateway->setPickUpPointFlag(false);
        $gateway->setPickUpPointName('');
        $this->_objectManager->get(ShippingMethodGatewayRepositoryInterface::class)->save($gateway);
    }

    /**
     * @return bool
     */
    private function isGatewayRowActive(): bool
    {
        return (bool) $this->_objectManager->get(ShippingMethodGatewayRepositoryInterface::class)
            ->loadShipping(self::KID, 'klarna_session_id')
            ->getIsActive();
    }

    /**
     * @param array $order
     */
    private function dispatchValidate(array $order): void
    {
        // A real callback is a fresh process: drop the KSS flag memoized while the fixture collected rates
        $this->_objectManager->get(KcoSession::class)->getKssValidator()->clearKssFlag();
        $this->getRequest()->setMethod(Http::METHOD_POST);
        $this->getRequest()->setContent(json_encode($order));
        $this->dispatch('kco/api/validate/id/' . self::KID);
    }

    /**
     * @param array $order
     */
    private function dispatchPush(array $order): void
    {
        $this->checkoutMock->method('getOrder')->willReturn(
            array_merge($order, ['is_successful' => true, 'status' => 'checkout_complete'])
        );
        $this->omMock->method('getOrder')->willReturn(['order_id' => self::KID, 'klarna_reference' => '12345']);
        $this->omMock->method('updateMerchantReferences')->willReturn([]);
        $this->omMock->method('acknowledgeOrder')->willReturn(['is_successful' => true]);

        $this->getRequest()->setRouteName(null)->setModuleName(null)->setControllerName(null)->setActionName(null)
            ->setDispatched(false)->setPathInfo('/kco/api/push/id/' . self::KID)->setContent('');
        $this->getResponse()->clearBody();
        $this->getResponse()->clearHeaders();
        $this->getResponse()->setHttpResponseCode(200);
        $this->getRequest()->setMethod(Http::METHOD_POST);
        $this->dispatch('kco/api/push/id/' . self::KID);
    }

    /**
     * @param array $selected
     * @return array
     */
    private function buildOrder(array $selected): array
    {
        $address = [
            'city' => 'City', 'country' => 'US', 'email' => 'customer@example.com',
            'family_name' => 'Lastname', 'given_name' => 'Firstname', 'phone' => '040123456',
            'postal_code' => '12345', 'street_address' => 'Street', 'region' => 'California',
        ];
        return [
            'order_id' => self::KID, 'status' => 'checkout_incomplete',
            'billing_address' => $address, 'shipping_address' => $address,
            'order_lines' => [[
                'image_url' => '', 'name' => 'Simple Product',
                'product_url' => 'http://localhost/index.php/simple-product.html', 'quantity' => 1,
                'reference' => 'simple', 'tax_rate' => 0, 'total_amount' => 1000, 'total_discount_amount' => 0,
                'total_tax_amount' => 0, 'type' => 'physical', 'unit_price' => 1000,
            ], [
                'name' => 'DHL Express', 'quantity' => 1, 'reference' => self::TMS_ID, 'tax_rate' => 0,
                'total_amount' => 5900, 'total_discount_amount' => 0, 'total_tax_amount' => 0,
                'type' => 'shipping_fee', 'unit_price' => 5900,
            ]],
            'selected_shipping_option' => $selected,
            'order_amount' => 6900,
        ];
    }
}
