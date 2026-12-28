<?php
declare(strict_types=1);

namespace Pushwoosh\Delivery\Setup\Patch\Data;

use Magento\Customer\Model\Customer;
use Magento\Customer\Setup\CustomerSetup;
use Magento\Customer\Setup\CustomerSetupFactory;
use Magento\Eav\Model\Entity\Attribute\SetFactory;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Framework\Setup\Patch\PatchRevertableInterface;
use Pushwoosh\Delivery\Model\UserIdAssigner;
use Pushwoosh\Delivery\Plugin\AddDeliveriesToContact;

// pw_user_id is a text input on no form, so General → UserID lists it; ProtectDeliveryAttributes keeps shoppers off it.
class AddDeliveryCustomerAttributes implements DataPatchInterface, PatchRevertableInterface
{
    private const ATTRIBUTES = [
        UserIdAssigner::ATTRIBUTE => [
            'type' => 'varchar',
            'input' => 'text',
            'label' => 'Pushwoosh UserID',
        ],
        AddDeliveriesToContact::SENT_ATTRIBUTE => [
            'type' => 'int',
            'input' => 'hidden',
            'label' => 'Pushwoosh Deliveries Sent',
        ],
    ];

    /**
     * @var ModuleDataSetupInterface
     */
    private $moduleDataSetup;

    /**
     * @var CustomerSetupFactory
     */
    private $customerSetupFactory;

    /**
     * @var SetFactory
     */
    private $attributeSetFactory;

    public function __construct(
        ModuleDataSetupInterface $moduleDataSetup,
        CustomerSetupFactory $customerSetupFactory,
        SetFactory $attributeSetFactory
    ) {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->customerSetupFactory = $customerSetupFactory;
        $this->attributeSetFactory = $attributeSetFactory;
    }

    public function apply()
    {
        $this->moduleDataSetup->getConnection()->startSetup();
        /** @var CustomerSetup $customerSetup */
        $customerSetup = $this->customerSetupFactory->create(['setup' => $this->moduleDataSetup]);
        $attributeSetId = $customerSetup->getEavConfig()->getEntityType(Customer::ENTITY)->getDefaultAttributeSetId();
        $attributeGroupId = $this->attributeSetFactory->create()->getDefaultGroupId($attributeSetId);

        foreach (self::ATTRIBUTES as $code => $definition) {
            if ($customerSetup->getAttributeId(Customer::ENTITY, $code)) {
                continue;
            }
            $customerSetup->addAttribute(Customer::ENTITY, $code, $definition + [
                'required' => false,
                'visible' => false,
                'system' => false,
                'user_defined' => false,
                'is_visible_in_grid' => false,
                'is_used_in_grid' => false,
                'is_filterable_in_grid' => false,
                'is_searchable_in_grid' => false,
                'position' => 1000,
            ]);
            $customerSetup->getEavConfig()->getAttribute(Customer::ENTITY, $code)
                ->addData(['attribute_set_id' => $attributeSetId, 'attribute_group_id' => $attributeGroupId])
                ->save();
        }

        $this->moduleDataSetup->getConnection()->endSetup();

        return $this;
    }

    public function revert()
    {
        $this->moduleDataSetup->getConnection()->startSetup();
        $customerSetup = $this->customerSetupFactory->create(['setup' => $this->moduleDataSetup]);
        foreach (array_keys(self::ATTRIBUTES) as $code) {
            $customerSetup->removeAttribute(Customer::ENTITY, $code);
        }
        $this->moduleDataSetup->getConnection()->endSetup();
    }

    public function getAliases()
    {
        return [];
    }

    public static function getDependencies()
    {
        return [];
    }
}
