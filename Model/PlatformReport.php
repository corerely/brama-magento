<?php

declare(strict_types=1);

namespace Brama\Waf\Model;

use Magento\Backend\App\Area\FrontNameResolver;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Module\ModuleListInterface;

/**
 * The platform report (GLOSSARY.md) that goes in the status ship sends: what Brama Cloud needs to
 * fit the Magento preset to this shop (PLAN.md, H7.6).
 */
class PlatformReport
{
    /**
     * The Magento modules of the preset's six payment modules, whose callbacks the preset allows
     * (docs/install.md, "Magento's defaults"). Braintree is two: the PayPal_Braintree Magento
     * bundles (paypal/module-braintree-core) and Gene's (gene/module-braintree), which registers
     * as Magento_Braintree.
     */
    public const PAYMENT_MODULES = [
        'Magento_Paypal',
        'Adyen_Payment',
        'Mollie_Payment',
        'StripeIntegration_Payments',
        'Amazon_Pay',
        'PayPal_Braintree',
        'Magento_Braintree',
    ];

    public function __construct(
        private readonly ProductMetadataInterface $product,
        private readonly FrontNameResolver $adminFrontName,
        private readonly ModuleListInterface $modules,
    ) {
    }

    /**
     * @return array{name: string, version: string, admin_path: string, payment_modules: list<string>}
     *         the admin path as `bin/magento info:adminuri` gives it, without slashes: env.php's
     *         backend/frontName, or the custom admin path when one is used; the payment modules
     *         that are installed and enabled
     */
    public function report(): array
    {
        return [
            'name' => $this->product->getName(),
            'version' => $this->product->getVersion(),
            'admin_path' => (string) $this->adminFrontName->getFrontName(),
            'payment_modules' => array_values(array_filter(self::PAYMENT_MODULES, $this->modules->has(...))),
        ];
    }
}
