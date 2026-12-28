<?php

namespace Pushwoosh\Customer\Model;

use Pushwoosh\Core\Helper\Curl;
use Pushwoosh\Core\Helper\Data as CoreHelper;
use Pushwoosh\Core\Logger\Logger as PushwooshLogger;
use Pushwoosh\Core\Model\UserIdResolver;
use Pushwoosh\Customer\Helper\Data as CustomerHelper;
use Pushwoosh\Customer\Model\Config\CronConfig;
use \Magento\Customer\Api\AddressRepositoryInterface;
use Magento\Customer\Model\CustomerFactory;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Customer\Model\ResourceModel\Customer\CollectionFactory as CustomerResourceCollectionFactory;
use Magento\Eav\Model\ResourceModel\Entity\Attribute;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Customer as MageCustomer;
use Magento\Newsletter\Model\SubscriberFactory;
use Magento\Store\Model\StoreManagerInterface;
class Customer
{
    const PW_CUSTOMER_ID = 'pw_customer_id';

    const PW_SYNC_STATUS = "pw_sync_status";

    const PW_SYNCED_PHONE = 'pw_synced_phone';

    const PW_SYNC_ATTEMPTS = 'pw_sync_attempts';

    // after this many rejected sends the cron stops retrying a customer until it is saved again
    public const MAX_SYNC_ATTEMPTS = 5;

    // the queue consumer gets this head start on a fresh registration before the cron sends it
    private const REGISTRATION_GRACE_SECONDS = 300;

    // an older registration is synced as a contact only, so a late backlog does not start welcome journeys
    private const REGISTRATION_EVENT_MAX_AGE_SECONDS = 86400;

    const EVENT_REGISTERED = 'PW_CustomerRegistered';

    // contactBody() fills these itself; a custom field mapped onto one would silently replace it
    public const SYSTEM_CONTACT_KEYS = [
        'email', 'userId', 'firstName', 'lastName', 'phone', 'country', 'city',
        'acceptsMarketing', 'smsConsent', 'whatsappConsent',
    ];

    // set by contactBody() only when a consent attribute is selected; otherwise a mapping may still supply them
    public const CONSENT_CONTACT_KEYS = ['smsConsent', 'whatsappConsent'];

    private const DEVICE_TYPE_EMAIL = 14;

    private const DEVICE_TYPE_SMS = 18;

    private const DEVICE_TYPE_WHATSAPP = 21;

    // device-api stores a WhatsApp contact under this prefix, so the number alone would hit the SMS one
    private const WHATSAPP_HWID_PREFIX = 'whatsapp:';

    /**
     * @var AddressRepositoryInterface
     */
    protected $addressRepository;

    /**
     * @var CustomerResourceCollectionFactory
     */
    protected $customerResourceCollectionFactory;

    /**
     * @var CustomerFactory
     */
    protected $customerFactory;

    /**
     * @var CustomerResource
     */
    protected $customerResource;

    /**
     * @var CustomerHelper
     */
    protected $customerHelper;

    /**
     * @var CoreHelper
     */
    private $coreHelper;

    /**
     * @var Curl
     */
    protected $curl;

    /**
     * @var TypeListInterface
     */
    protected $cacheTypeList;

    /**
     * @var Attribute
     */
    protected $eavAttribute;

    /**
     * @var CustomerRepositoryInterface
     */
    protected $customerRepository;

    /**
     * @var PushwooshLogger
     */
    private $logger;

    /**
     * @var StoreManagerInterface
     */
    protected $storeManager;
    /**
     * @var SubscriberFactory
     */
    protected $subscriberFactory;

    /**
     * @var PhoneNormalizer
     */
    private $phoneNormalizer;

    /**
     * @var UserIdResolver
     */
    private $userIdResolver;

    /**
     * @var array<string, true>
     */
    private $warnedSystemKeys = [];

    /**
     * Customer constructor.
     * @param CustomerResourceCollectionFactory $customerResourceCollectionFactory
     * @param CustomerRepositoryInterface $customerRepositoryInterface
     * @param CustomerFactory $customerFactory
     * @param CustomerResource $customerResource
     * @param CustomerHelper $customerHelper
     * @param CoreHelper $coreHelper
     * @param Curl $curl
     * @param Attribute $eavAttribute
     * @param TypeListInterface $cacheTypeList
     * @param PushwooshLogger $logger
     * @param SubscriberFactory $subscriberFactory
     * @param AddressRepositoryInterface $addressRepository
     * @param StoreManagerInterface $storeManager
     * @param PhoneNormalizer $phoneNormalizer
     * @param UserIdResolver $userIdResolver
     */
    public function __construct(
        CustomerResourceCollectionFactory $customerResourceCollectionFactory,
        CustomerRepositoryInterface $customerRepositoryInterface,
        CustomerFactory $customerFactory,
        CustomerResource $customerResource,
        CustomerHelper $customerHelper,
        CoreHelper $coreHelper,
        Curl $curl,
        Attribute $eavAttribute,
        TypeListInterface $cacheTypeList,
        PushwooshLogger $logger,
        SubscriberFactory $subscriberFactory,
        AddressRepositoryInterface $addressRepository,
        StoreManagerInterface $storeManager,
        PhoneNormalizer $phoneNormalizer,
        UserIdResolver $userIdResolver
    ) {

        $this->customerResourceCollectionFactory = $customerResourceCollectionFactory;
        $this->customerRepository = $customerRepositoryInterface;
        $this->customerFactory = $customerFactory;
        $this->customerResource = $customerResource;
        $this->customerHelper = $customerHelper;
        $this->coreHelper = $coreHelper;
        $this->curl = $curl;
        $this->cacheTypeList = $cacheTypeList;
        $this->eavAttribute = $eavAttribute;
        $this->logger = $logger;
        $this->subscriberFactory = $subscriberFactory;
        $this->addressRepository = $addressRepository;
        $this->storeManager = $storeManager;
        $this->phoneNormalizer = $phoneNormalizer;
        $this->userIdResolver = $userIdResolver;
    }

    /**
     * Pushwoosh UserID; a guest checkout with a registered customer's email gets that customer's UserID.
     *
     * @param MageCustomer|null $customer
     * @param int|string|null $storeId
     */
    public function getUserId($customer, $storeId, string $email): string
    {
        if ($customer === null && $email !== '') {
            $customer = $this->findCustomerByEmail($email, $storeId);
        }

        return $this->userIdResolver->resolve($customer, $storeId, $email);
    }

    private function findCustomerByEmail(string $email, $storeId): ?MageCustomer
    {
        try {
            $customer = $this->customerFactory->create();
            $customer->setWebsiteId($this->storeManager->getStore($storeId)->getWebsiteId());
            $customer->loadByEmail($email);

            return $customer->getId() ? $customer : null;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * @param $customerId
     * @return MageCustomer
     */
    public function getCustomerById($customerId){
        $customerModel = $this->customerFactory->create();
        $this->customerResource->load($customerModel, $customerId);

        return $customerModel;
    }

    /**
     * @param int|string|null $billingId
     * @return \Magento\Customer\Api\Data\AddressInterface|null
     */
    private function getBillingAddress($billingId = null)
    {
        if ($billingId) {
            try {
                return $this->addressRepository->getById($billingId);
            } catch (\Exception $exception) {
            }
        }
        return null;
    }

    public function getFieldValues($customer)
    {
        $fieldValues = [];
        $customAttributes = $this->customerHelper->getMapCustomFields();
        if (!empty($customAttributes)) {
            foreach (json_decode($customAttributes) as $attribute) {
                $value ='';
                if(strncmp($attribute->customer_field_id,'shipping__',10) === 0 ){
                    if($customer->getDefaultShippingAddress()){
                        $value = $customer->getDefaultShippingAddress()->getData(substr($attribute->customer_field_id,10));
                    }
                }elseif (strncmp($attribute->customer_field_id,'billing__',9) === 0){
                    if($customer->getDefaultBillingAddress()){
                        $value = $customer->getDefaultBillingAddress()->getData(substr($attribute->customer_field_id,9));
                    }
                }else{
                    if($attr = $customer->getResource()->getAttribute($attribute->customer_field_id)){
                        $value = $attr->getFrontend()->getValue($customer);
                    }else {
                        $value = $customer->getData($attribute->customer_field_id);
                    }
                }

                $fieldValues[$attribute->pw_customer_field_id] = $value;
            }
        }
        return $fieldValues;
    }

    /**
     * @param $customerId
     * @param $syncStatus
     * @param $contactId
     * @param $ecomCustomerId
     * @throws \Magento\Framework\Exception\AlreadyExistsException
     */
    public function saveResult($customerId, $syncStatus, $ecomCustomerId)
    {
        $customerModel = $this->customerFactory->create();
        if ($customerId) {
            $this->customerResource->load($customerModel, $customerId);
        }

        $customerModel->setPwSyncStatus($syncStatus);
        if ($syncStatus === CronConfig::SYNCED && (int)$customerModel->getData(self::PW_SYNC_ATTEMPTS)) {
            $customerModel->setData(self::PW_SYNC_ATTEMPTS, 0);
        }
        if ($ecomCustomerId) {
            $customerModel->setPwCustomerId($ecomCustomerId);
        }
        $this->customerResource->save($customerModel);
    }

    /**
     * @param int|string|null $storeId store the contact is synced for; defaults to the customer's own
     */
    public  function contactBody($customer, $storeId = null): array
    {
        $contact['email'] = $customer->getEmail();
        $contact['firstName'] = $customer->getFirstname();
        $contact['lastName'] = $customer->getLastname();
        $storeId = $storeId ?: $this->resolveStoreId($customer);
        $billing = $this->getBillingAddress($customer->getDefaultBilling());
        $contact['phone'] = $this->getAttributePhone($customer, $storeId) ?? ($billing ? $billing->getTelephone() : null);
        $contact['country'] = $billing ? $billing->getCountryId() : null;
        $contact['city'] = $billing ? $billing->getCity() : null;
        $contact['acceptsMarketing'] = (int)$this->subscriberFactory->create()->loadBySubscriberEmail($customer->getEmail(), $customer->getWebsiteId())->isSubscribed();

        $contact['userId'] = $this->getUserId($customer, $storeId, (string)$customer->getEmail());
        $consents = [
            'smsConsent' => $this->customerHelper->getSmsConsentAttribute($storeId),
            'whatsappConsent' => $this->customerHelper->getWhatsappConsentAttribute($storeId),
        ];
        foreach ($consents as $tag => $attributeCode) {
            if ($attributeCode !== '') {
                $contact[$tag] = $this->isConsentGiven($customer, $attributeCode) ? 1 : 0;
            }
        }

        $systemKeys = array_change_key_case($contact, CASE_LOWER);
        $fieldValues = $this->getFieldValues($customer);
        foreach ($fieldValues as $key => $value) {
            if (array_key_exists(strtolower((string)$key), $systemKeys)) {
                $this->warnMappedSystemKey((string)$key);
                continue;
            }
            $contact[$key] = $value;
        }

        return $contact;
    }

    /**
     * A registration form often keeps the phone on the customer, while the billing address appears only at checkout.
     */
    private function getAttributePhone($customer, $storeId): ?string
    {
        $code = $this->customerHelper->getPhoneAttribute($storeId);
        $phone = $code === '' ? '' : trim((string)$customer->getData($code));

        return $phone === '' ? null : $phone;
    }

    public static function isSystemContactKey(string $key): bool
    {
        return in_array(strtolower($key), array_map('strtolower', self::SYSTEM_CONTACT_KEYS), true);
    }

    // once per key and process, so a cron run over thousands of customers logs it once
    private function warnMappedSystemKey(string $key): void
    {
        $normalized = strtolower($key);
        if (isset($this->warnedSystemKeys[$normalized])) {
            return;
        }
        $this->warnedSystemKeys[$normalized] = true;
        $this->logger->warning('MODULE Customer: custom field mapping targets a tag the extension sets itself, mapping ignored', [
            'tag' => $key,
        ]);
    }

    /**
     * Boolean attributes store 1/0, select ones an option id, so the option label is checked as well.
     */
    private function isConsentGiven($customer, string $attributeCode): bool
    {
        $values = [$customer->getData($attributeCode)];
        $attribute = $customer->getResource()->getAttribute($attributeCode);
        if ($attribute) {
            $values[] = $attribute->getFrontend()->getValue($customer);
        }

        foreach ($values as $value) {
            if (is_scalar($value)
                && in_array(strtolower(trim((string)$value)), ['1', 'yes', 'y', 'true', 'on'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Customers created in the admin have store 0, which carries no store-level Pushwoosh settings.
     *
     * @return int|string|null
     */
    public function resolveStoreId($customer)
    {
        $storeId = $customer->getStoreId();
        if ($storeId) {
            return $storeId;
        }

        try {
            return $this->storeManager->getWebsite($customer->getWebsiteId())->getDefaultStore()->getId();
        } catch (\Exception $e) {
            return null;
        }
    }

    public function updateCustomers()
    {
        $lastUpdate = $this->customerHelper->getLastCustomerUpdateSync();
        $numberOfCustomers = (int)$this->customerHelper->getNumberOfCustomers();
        $customers = $this->customerResourceCollectionFactory->create()
            ->addAttributeToSelect('*')
            ->addAttributeToFilter(self::PW_SYNC_STATUS, ['eq' => CronConfig::SYNCED])
            ->addAttributeToFilter('updated_at', ['gt' => $lastUpdate])
            ->setOrder('updated_at', 'asc')
            ->setPageSize($numberOfCustomers);
        foreach ($customers as $customer) {
            try {
                $this->updateCustomer($customer);
            } catch (\Exception $e) {
                $this->logger->error('MODULE: Customer update failed', ['customer_id' => $customer->getId(), 'error' => $e->getMessage()]);
            }
            $lastUpdate = $customer->getUpdatedAt();
        }
        if (isset($lastUpdate)) {
            $this->customerHelper->setLastCustomerUpdateSync($lastUpdate);
            $this->cacheTypeList->cleanType('config');
        }
    }

    /**
     * @throws \Exception
     */
    public function createCustomer($data, $storeId): string {
        if(empty($data['email'])) {
            throw new \Exception("Email is required in createCustomer");
        }

        $data['acceptsMarketing'] = (int)$this->subscriberFactory->create()->loadBySubscriberEmail($data['email'],$this->storeManager->getStore($storeId)->getWebsiteId())->isSubscribed();
        $this->updateCustomerInternal($data, $storeId);

        return $data['email'];
    }

    /**
     * Guest shoppers exist only as the billing address of their cart or order.
     *
     * @param string|null $email overrides the billing address email, which a cart may not have yet
     * @throws \Exception
     */
    public function createGuestCustomer($billingAddress, $storeId, ?string $email = null): string
    {
        $email = $email ?: $billingAddress->getEmail();
        return $this->createCustomer([
            'email' => $email,
            'userId' => $this->getUserId(null, $storeId, (string)$email),
            'firstName' => $billingAddress->getFirstname(),
            'lastName' => $billingAddress->getLastname(),
            'phone' => $billingAddress->getTelephone(),
            'country' => $billingAddress->getCountryId(),
            'city' => $billingAddress->getCity(),
            'fieldValues' => [],
        ], $storeId);
    }

    /**
     * @param int|string|null $storeId store of the order or cart, so the contact lands in the same project as its event
     * @throws \Exception
     */
    public function updateCustomer($customer, $storeId = null): string
    {
        $storeId = $storeId ?: $this->resolveStoreId($customer);
        try {
            $contact = $this->contactBody($customer, $storeId);
            $phones = $this->updateCustomerInternal($contact, $storeId);
        } catch (\Throwable $e) {
            if (Curl::isPushwooshUnavailable($e)) {
                $this->markFailed($customer->getId());
            }
            throw $e;
        }
        $email = $contact['email'];
        $this->unregisterStalePhone($customer, $phones, $storeId);
        $this->registerAppDevice($customer, (string)$contact['userId'], $storeId);
        $this->saveResult($customer->getId(), CronConfig::SYNCED, $email);

        return $email;
    }

    /**
     * A synced customer is otherwise never resent: the update cron moves its cursor past failures.
     */
    private function markFailed($customerId): void
    {
        $customerModel = $this->getCustomerById($customerId);
        if (!$customerModel->getId()
            || in_array((int)$customerModel->getData(self::PW_SYNC_STATUS), CronConfig::REGISTRATION_STATUSES, true)) {
            return;
        }

        $customerModel->setData(self::PW_SYNC_STATUS, CronConfig::FAIL_SYNCED);
        $this->customerResource->saveAttribute($customerModel, self::PW_SYNC_STATUS);
    }

    /**
     * Flags a new customer so the cron sends PW_CustomerRegistered if the queue never does.
     */
    public function markRegistrationPending($customerId): void
    {
        $customerModel = $this->getCustomerById($customerId);
        if (!$customerModel->getId()) {
            return;
        }

        $customerModel->setData(self::PW_SYNC_STATUS, CronConfig::REGISTRATION_PENDING);
        $this->customerResource->saveAttribute($customerModel, self::PW_SYNC_STATUS);
    }

    /**
     * A saved customer may have fixed the data Pushwoosh rejected, so the cron tries it again.
     */
    public function resetSyncAttempts($customerId): void
    {
        $customerModel = $this->getCustomerById($customerId);
        if (!$customerModel->getId() || !(int)$customerModel->getData(self::PW_SYNC_ATTEMPTS)) {
            return;
        }

        $customerModel->setData(self::PW_SYNC_ATTEMPTS, 0);
        $this->customerResource->saveAttribute($customerModel, self::PW_SYNC_ATTEMPTS);
    }

    private function countFailedAttempt($customer): void
    {
        $customer->setData(self::PW_SYNC_ATTEMPTS, (int)$customer->getData(self::PW_SYNC_ATTEMPTS) + 1);
        $this->customerResource->saveAttribute($customer, self::PW_SYNC_ATTEMPTS);
    }

    /**
     * Moves the sync status only if it still holds $from, so the cron and the queue consumer never both win.
     */
    private function swapSyncStatus($customerId, int $from, int $to): bool
    {
        $attribute = $this->customerResource->getAttribute(self::PW_SYNC_STATUS);

        return $this->customerResource->getConnection()->update(
            $attribute->getBackendTable(),
            ['value' => $to],
            [
                'attribute_id = ?' => (int)$attribute->getId(),
                'entity_id = ?' => (int)$customerId,
                'value = ?' => $from,
            ]
        ) === 1;
    }

    /**
     * Sends PW_CustomerRegistered once: a customer already sent by the cron or the consumer is skipped.
     * A failure puts the registration back to pending, so the cron resends it.
     *
     * @return string|null email of the sent contact, null when the registration was already taken
     * @throws \Exception
     */
    public function syncRegisteredCustomer($customer): ?string
    {
        if (!$this->swapSyncStatus($customer->getId(), CronConfig::REGISTRATION_PENDING, CronConfig::REGISTRATION_SENDING)) {
            return null;
        }

        try {
            $storeId = $this->resolveStoreId($customer);
            $contact = $this->contactBody($customer, $storeId);
            $userId = $contact['userId'];
            $email = $contact['email'];
            $phones = $this->updateCustomerInternal($contact, $storeId);
            $this->unregisterStalePhone($customer, $phones, $storeId);
            $this->registerAppDevice($customer, (string)$userId, $storeId);
            if ($this->isStaleRegistration($customer)) {
                $this->logger->info('MODULE Customer: registration too old, PW_CustomerRegistered skipped', [
                    'customer_id' => $customer->getId(),
                    'created_at' => $customer->getCreatedAt(),
                ]);
            } else {
                $this->curl->postEvent(self::EVENT_REGISTERED, $email, $userId, [
                    'customerId' => (string)$customer->getId(),
                    'email' => $email,
                    'firstName' => $customer->getFirstname(),
                    'lastName' => $customer->getLastname(),
                    'storeId' => (int)$storeId,
                    'createdDate' => $this->toUtcIso8601($customer->getCreatedAt()),
                ], $storeId);
            }
        } catch (\Throwable $e) {
            $this->swapSyncStatus($customer->getId(), CronConfig::REGISTRATION_SENDING, CronConfig::REGISTRATION_PENDING);
            throw $e;
        }
        $this->saveResult($customer->getId(), CronConfig::SYNCED, $email);

        return $email;
    }

    private function isStaleRegistration($customer): bool
    {
        $createdAt = (string)$customer->getCreatedAt();

        return $createdAt !== ''
            && (new \DateTime($createdAt, new \DateTimeZone('UTC')))->getTimestamp()
                < time() - self::REGISTRATION_EVENT_MAX_AGE_SECONDS;
    }

    /**
     * Magento keeps customer_entity.created_at in UTC without a zone, which Pushwoosh cannot tell apart.
     */
    private function toUtcIso8601($date): ?string
    {
        if (empty($date)) {
            return null;
        }

        return (new \DateTime((string)$date, new \DateTimeZone('UTC')))->format(DATE_ATOM);
    }

    /**
     * Country and City in the form device-api writes from GeoIP ("ae", "ae, dubai"), which the requests skip.
     */
    private function locationTags(?string $country, ?string $city, $storeId): array
    {
        $country = strtolower(trim((string)($country ?: $this->customerHelper->getDefaultCountry($storeId))));
        if ($country === '') {
            return [];
        }

        $tags = ['Country' => $country];
        $city = trim((string)$city);
        if ($city !== '') {
            $tags['City'] = $country . ', ' . mb_strtolower($city);
        }

        return $tags;
    }

    /**
     * @return array<int, string|null> phone registered per device type, null where the channel got none
     * @throws \Exception
     */
    private function updateCustomerInternal($contactData, $storeId = null): array
    {
        $this->logger->info('updateCustomer internal', ['tags' => array_keys($contactData), 'store_id' => $storeId]);

        $email = $contactData['email'];
        if (empty($email)) {
            throw new \Exception("email is missing from contact data");
        }

        $userId = isset($contactData['userId']) && (string)$contactData['userId'] !== '' ? (string)$contactData['userId'] : $email;
        unset($contactData['email'], $contactData['userId']);
        $rawPhone = $contactData['phone'] ?? null;
        $country = $contactData['country'] ?? null;
        $city = $contactData['city'] ?? null;
        unset($contactData['phone'], $contactData['country'], $contactData['city']);
        $contactData = array_merge($contactData, $this->locationTags($country, $city, $storeId));

        $phone = $this->phoneNormalizer->toE164($rawPhone, $country, $storeId);
        if (!empty($rawPhone) && $phone === null) {
            $this->logger->warning('MODULE: Customer phone is not a valid number, SMS and WhatsApp contacts skipped', [
                'country' => $country,
                'store_id' => $storeId,
            ]);
        }

        $phones = [self::DEVICE_TYPE_SMS => $phone, self::DEVICE_TYPE_WHATSAPP => $phone];
        if ($this->customerHelper->isSmsConsentRequired($storeId) && ($contactData['smsConsent'] ?? 0) !== 1) {
            $phones[self::DEVICE_TYPE_SMS] = null;
        }
        if ($this->customerHelper->isWhatsappConsentRequired($storeId)
            && ($contactData['whatsappConsent'] ?? 0) !== 1) {
            $phones[self::DEVICE_TYPE_WHATSAPP] = null;
        }

        $this->curl->registerDevice($email, $userId, self::DEVICE_TYPE_EMAIL, $contactData, $storeId);
        foreach (array_filter($phones) as $deviceType => $number) {
            try {
                $this->curl->registerDevice($number, $userId, $deviceType, $contactData, $storeId);
            } catch (\Exception $e) {
                $this->logger->error('MODULE: Customer phone contact sync failed', [
                    'device_type' => $deviceType,
                    'store_id' => $storeId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $phones;
    }

    // The app and website devices join the customer's profile; a failure leaves the contact sync done.
    private function registerAppDevice($customer, string $userId, $storeId): void
    {
        if ($userId === '') {
            return;
        }

        $codes = [$this->customerHelper->getHwidAttribute($storeId), $this->customerHelper->getWebHwidAttribute($storeId)];
        $hwids = [];
        foreach (array_unique(array_filter($codes)) as $code) {
            $hwid = trim((string)$customer->getData($code));
            if ($hwid !== '') {
                $hwids[$hwid] = true;
            }
        }

        foreach (array_keys($hwids) as $hwid) {
            $this->registerUser($customer, (string)$hwid, $userId, $storeId);
        }
    }

    private function registerUser($customer, string $hwid, string $userId, $storeId): void
    {
        try {
            $this->curl->registerUser($hwid, $userId, $storeId);
        } catch (\Throwable $e) {
            // Curl has logged a request error itself
            if (!$e instanceof \GuzzleHttp\Exception\GuzzleException) {
                $this->logger->error('MODULE: Customer app device link failed', [
                    'customer_id' => $customer->getId(),
                    'store_id' => $storeId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Unsubscribes each channel's last synced number once that channel no longer carries it.
     * Numbers are kept per channel, so a channel without consent is not unregistered on every sync.
     *
     * @param array<int, string|null> $phones
     * @param int|string|null $storeId
     */
    private function unregisterStalePhone($customer, array $phones, $storeId): void
    {
        if (!$customer->getId()) {
            return;
        }

        $stored = (string)$customer->getData(self::PW_SYNCED_PHONE);
        $synced = json_decode($stored, true);
        $synced = is_array($synced) ? $synced : [];
        $next = [];
        foreach ($phones as $deviceType => $number) {
            $old = (string)($synced[$deviceType] ?? '');
            $next[$deviceType] = (string)$number;
            if ($old === '' || $old === $next[$deviceType]) {
                continue;
            }
            $hwid = $deviceType === self::DEVICE_TYPE_WHATSAPP ? self::WHATSAPP_HWID_PREFIX . $old : $old;
            try {
                $this->curl->unregisterDevice($hwid, $storeId);
            } catch (\Exception $e) {
                $this->logger->error('MODULE: Customer old phone unregister failed', [
                    'customer_id' => $customer->getId(),
                    'device_type' => $deviceType,
                    'store_id' => $storeId,
                    'error' => $e->getMessage(),
                ]);
                // kept, so the next sync retries the unregister
                $next[$deviceType] = $old;
            }
        }

        $next = array_filter($next, 'strlen');
        $value = $next ? (string)json_encode($next) : '';
        if ($value !== $stored) {
            // saveAttribute leaves updated_at alone, so the update cron does not pick the customer up again
            $customer->setData(self::PW_SYNCED_PHONE, $value);
            $this->customerResource->saveAttribute($customer, self::PW_SYNCED_PHONE);
        }
    }

    public function syncCustomers(){
        $this->logger->info('syncCustomers');

        if (!$this->customerHelper->isCustomerSyncingEnabled()) {
            return;
        }

        $this->logger->info('syncCustomers enabled');

        // update already synced customers
        $this->updateCustomers();
        $numberOfCustomers = (int)$this->customerHelper->getNumberOfCustomers();

        $notSynced = $this->unsyncedCustomers($numberOfCustomers)
            ->addAttributeToFilter([
                ['attribute' => self::PW_SYNC_STATUS, 'null' => true],
                // SENDING stays in: a send that crashed mid-way is recovered here as a plain update
                ['attribute' => self::PW_SYNC_STATUS, 'nin' => [CronConfig::SYNCED, CronConfig::REGISTRATION_PENDING]],
            ]);
        foreach ($notSynced as $customer) {
            $this->syncWithRetryCount($customer, function ($customer) {
                $this->updateCustomer($customer);
            });
        }
    }

    /**
     * Sent apart from syncCustomers and more often, since a welcome journey cannot wait for the hourly sync.
     */
    public function syncPendingRegistrations(): void
    {
        if (!$this->customerHelper->isCustomerSyncingEnabled()) {
            return;
        }

        $numberOfCustomers = (int)$this->customerHelper->getNumberOfCustomers();
        $pendingRegistrations = $this->unsyncedCustomers($numberOfCustomers)
            ->addAttributeToFilter(self::PW_SYNC_STATUS, ['eq' => CronConfig::REGISTRATION_PENDING])
            ->addAttributeToFilter('created_at', ['lteq' => gmdate('Y-m-d H:i:s', time() - self::REGISTRATION_GRACE_SECONDS)]);
        foreach ($pendingRegistrations as $customer) {
            $this->syncWithRetryCount($customer, function ($customer) {
                $this->syncRegisteredCustomer($customer);
            });
        }
    }

    /**
     * Newest first, so a backlog of old customers Pushwoosh keeps rejecting never crowds out fresh ones.
     */
    private function unsyncedCustomers(int $pageSize)
    {
        return $this->customerResourceCollectionFactory->create()
            ->addAttributeToSelect('*')
            ->addAttributeToFilter([
                ['attribute' => self::PW_SYNC_ATTEMPTS, 'null' => true],
                ['attribute' => self::PW_SYNC_ATTEMPTS, 'lt' => self::MAX_SYNC_ATTEMPTS],
            ])
            ->setOrder('entity_id', 'desc')
            ->setPageSize($pageSize);
    }

    /**
     * An outage is not the customer's fault, so only rejected sends count towards MAX_SYNC_ATTEMPTS.
     */
    private function syncWithRetryCount($customer, callable $sync): void
    {
        try {
            $sync($customer);
        } catch (\Exception $e) {
            $this->logger->error('MODULE: Customer sync failed', ['customer_id' => $customer->getId(), 'error' => $e->getMessage()]);
            if (!Curl::isPushwooshUnavailable($e)) {
                $this->countFailedAttempt($customer);
            }
        }
    }
}

