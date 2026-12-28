<?php
declare(strict_types=1);

namespace Pushwoosh\Delivery\Model\Mview;

use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\ServerException;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;
use Magento\Framework\Mview\ActionInterface;
use Pushwoosh\Core\Helper\Curl;
use Pushwoosh\Core\Logger\Logger;
use Pushwoosh\Customer\Model\Config\CronConfig;
use Pushwoosh\Customer\Model\Customer;
use Pushwoosh\Delivery\Model\Config;
use Pushwoosh\Delivery\Model\DeliveryEvents;

// Reads the changelog from its own cursor and deletes what it sent; Magento's indexer crons never run this view.
class DeliveryChanges implements ActionInterface
{
    public const VIEW_ID = 'pushwoosh_customer_delivery';

    private const CURSOR_FLAG = 'pushwoosh_delivery_changelog_version';
    private const FAILURES_FLAG = 'pushwoosh_delivery_changelog_failures';

    // runs that may stop on a 500 at the same change before it is skipped; 502-504, network errors and 429 retry forever
    private const MAX_ATTEMPTS = 5;

    private const BATCH = 200;

    /**
     * @var ResourceConnection
     */
    private $resource;

    /**
     * @var FlagManager
     */
    private $flagManager;

    /**
     * @var Customer
     */
    private $customer;

    /**
     * @var Curl
     */
    private $curl;

    /**
     * @var Config
     */
    private $config;

    /**
     * @var Logger
     */
    private $logger;

    public function __construct(
        ResourceConnection $resource,
        FlagManager $flagManager,
        Customer $customer,
        Curl $curl,
        Config $config,
        Logger $logger
    ) {
        $this->resource = $resource;
        $this->flagManager = $flagManager;
        $this->customer = $customer;
        $this->curl = $curl;
        $this->config = $config;
        $this->logger = $logger;
    }

    // The view only owns the triggers; changes are sent by run() from the cron.
    public function execute($ids)
    {
    }

    // Pushwoosh being down stops the run with the cursor before the change, so the next run resends it.
    public function run(int $maxChanges): void
    {
        if (!$this->resource->getConnection()->isTableExists($this->getChangelogTable())) {
            return;
        }

        $sent = 0;
        try {
            while ($sent < $maxChanges && ($changes = $this->readChanges($this->getCursor()))) {
                $customers = $this->syncCustomers($changes);
                foreach ($changes as $change) {
                    $target = $customers[(int)$change['entity_id']] ?? null;
                    if ($target) {
                        $this->sendEvents($target, $change);
                    }
                    $this->flagManager->saveFlag(self::CURSOR_FLAG, (int)$change['version_id']);
                }
                $sent += count($changes);
            }
        } finally {
            $this->resource->getConnection()->delete(
                $this->getChangelogTable(),
                ['version_id <= ?' => (int)$this->flagManager->getFlagData(self::CURSOR_FLAG)]
            );
        }
    }

    private function getChangelogTable(): string
    {
        return $this->resource->getTableName(self::VIEW_ID . '_cl');
    }

    // A recreated changelog numbers its versions from 1 again, below a cursor left from the old one.
    private function getCursor(): int
    {
        $cursor = (int)$this->flagManager->getFlagData(self::CURSOR_FLAG);
        $status = $this->resource->getConnection()->showTableStatus($this->getChangelogTable());
        $lastVersion = isset($status['Auto_increment']) ? (int)$status['Auto_increment'] - 1 : $cursor;
        if ($cursor > $lastVersion) {
            $this->flagManager->saveFlag(self::CURSOR_FLAG, 0);
            return 0;
        }

        return $cursor;
    }

    private function readChanges(int $afterVersion): array
    {
        $connection = $this->resource->getConnection();

        return $connection->fetchAll(
            $connection->select()
                ->from($this->getChangelogTable())
                ->where('version_id > ?', $afterVersion)
                ->order('version_id ASC')
                ->limit(self::BATCH)
        );
    }

    // The tag is resent whole, so one sync per customer covers all of its changes in the batch.
    private function syncCustomers(array $changes): array
    {
        $firstVersion = (int)$changes[0]['version_id'];
        $ret = [];
        foreach (array_unique(array_map('intval', array_column($changes, 'entity_id'))) as $customerId) {
            $customer = $this->customer->getCustomerById($customerId);
            if (!$customer->getId()) {
                continue;
            }
            $storeId = $this->customer->resolveStoreId($customer);
            if (!$this->config->isEnabled($storeId)) {
                continue;
            }

            // a pending registration is sent by the Customer module, with PW_CustomerRegistered
            $status = (int)$customer->getData(Customer::PW_SYNC_STATUS);
            if (!in_array($status, CronConfig::REGISTRATION_STATUSES, true)) {
                $this->call($firstVersion, function () use ($customer, $storeId) {
                    $this->customer->updateCustomer($customer, $storeId);
                }, ['customer_id' => $customerId]);
            }
            $ret[$customerId] = ['customer' => $customer, 'store_id' => $storeId];
        }

        return $ret;
    }

    private function sendEvents(array $target, array $change): void
    {
        $storeId = $target['store_id'];
        if (!$this->config->isEventsEnabled($storeId)) {
            return;
        }

        $customer = $target['customer'];
        $email = (string)$customer->getEmail();
        $userId = $this->customer->getUserId($customer, $storeId, $email);
        foreach (DeliveryEvents::fromChange($change) as [$event, $attributes]) {
            $this->call((int)$change['version_id'], function () use ($event, $email, $userId, $attributes, $storeId) {
                $this->curl->postEvent($event, $email, $userId, $attributes, $storeId);
            }, ['customer_id' => $customer->getId(), 'event' => $event]);
        }
    }

    // Rethrows while Pushwoosh is unreachable, or answers 500 with attempts left; anything else is logged and skipped.
    private function call(int $version, callable $send, array $context): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            if (Curl::isPushwooshUnavailable($e)
                && (!$this->isServerError($e) || $this->countFailure($version) < self::MAX_ATTEMPTS)) {
                throw $e;
            }
            // Curl has logged the request error itself
            if (!$e instanceof GuzzleException) {
                $this->logger->error('MODULE Delivery: change not sent', $context + ['error' => $e->getMessage()]);
            }
        }
    }

    // A 500 may come from the data and repeat forever; 502-504 are a gateway or an outage and pass.
    private function isServerError(\Throwable $e): bool
    {
        return $e instanceof ServerException && $e->getResponse()->getStatusCode() === 500;
    }

    private function countFailure(int $version): int
    {
        $failures = (array)$this->flagManager->getFlagData(self::FAILURES_FLAG);
        $count = ($failures['version'] ?? null) === $version ? (int)$failures['count'] + 1 : 1;
        $this->flagManager->saveFlag(self::FAILURES_FLAG, ['version' => $version, 'count' => $count]);
        if ($count >= self::MAX_ATTEMPTS) {
            $this->logger->error('MODULE Delivery: change skipped after repeated Pushwoosh errors', [
                'version_id' => $version,
            ]);
        }

        return $count;
    }
}
