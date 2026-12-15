<?php

declare(strict_types=1);

namespace Anibalealvarezs\MailchimpHubDriver\Drivers;

use Anibalealvarezs\ApiDriverCore\Classes\AggregationProfileTemplates;
use Anibalealvarezs\ApiDriverCore\Enums\FunnelRole;
use Anibalealvarezs\ApiDriverCore\Enums\FunnelStage;
use Anibalealvarezs\ApiDriverCore\Interfaces\AggregationProfileProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\AuthProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\CanonicalMetricDictionaryProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\ChanneledAccountableInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\FunnelCapabilityProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\MultiAccountAuthProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\PreAggregationProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\SyncDriverInterface;
use Anibalealvarezs\ApiDriverCore\Traits\SyncDriverTrait;
use Anibalealvarezs\MailchimpApi\Services\Marketing\MarketingApi;
use Anibalealvarezs\MailchimpHubDriver\Auth\MailchimpAuthProvider;
use Anibalealvarezs\MailchimpHubDriver\Conversions\MailchimpConvert;
use DateTime;
use Exception;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

class MailchimpDriver implements SyncDriverInterface, PreAggregationProviderInterface, AggregationProfileProviderInterface, CanonicalMetricDictionaryProviderInterface, ChanneledAccountableInterface, FunnelCapabilityProviderInterface
{
    use SyncDriverTrait;

    private ?AuthProviderInterface $authProvider = null;
    private ?LoggerInterface $logger = null;
    /** @var callable|null */
    private $dataProcessor = null;

    public function __construct(?AuthProviderInterface $authProvider = null, ?LoggerInterface $logger = null)
    {
        $this->authProvider = $authProvider;
        $this->logger = $logger;
    }

    public static function getCommonConfigKey(): ?string
    {
        return 'mailchimp';
    }

    public static function storeCredentials(array $credentials): void
    {
        $auth = new MailchimpAuthProvider();

        $accounts = $credentials['accounts'] ?? null;
        if (!empty($accounts) && is_array($accounts)) {
            // Un-nest if accounts are inside accounts.default.accounts
            if (isset($accounts['default']['accounts']) && is_array($accounts['default']['accounts'])) {
                $accounts = array_merge($accounts, $accounts['default']['accounts']);
                unset($accounts['default']);
            }

            foreach ($accounts as $accountId => $account) {
                if (is_array($account)) {
                    $auth->storeAccountCredentials((string) $accountId, $account);
                }
            }

            $legacy = $auth->getCredentialsForAccount('default');
            if (is_array($legacy) && (empty($legacy['api_key']) || !empty($legacy['accounts']))) {
                $auth->removeAccountCredentials('default');
            }

            return;
        }

        $accountId = $credentials['account_id'] ?? 'default';
        $auth->storeAccountCredentials($accountId, $credentials);
    }

    public static function getPublicResources(): array
    {
        return ['metrics' => 'mailchimp_metrics'];
    }

    public static function getFunnelRoles(): array
    {
        return [FunnelRole::CRM_MESSAGING, FunnelRole::COMMERCE_STORE];
    }

    public static function getFunnelStageSignals(): array
    {
        return [
            FunnelStage::TOFU->value => [
                'metrics' => ['sends'],
            ],
            FunnelStage::MOFU->value => [
                'metrics' => ['opens', 'clicks', 'clicks_unique'],
            ],
            FunnelStage::BOFU->value => [
                'metrics' => ['orders'],
                'value_metrics' => ['revenue'],
                'attribution_type' => 'source_of_truth',
            ],
            FunnelStage::RETENTION->value => [
                'metrics' => ['opens', 'clicks', 'orders'],
                'value_metrics' => ['revenue'],
            ],
        ];
    }

    public static function supportsObjectiveSplitting(): bool
    {
        return false;
    }

    public static function getIdentityBridgeCapabilities(): array
    {
        return [
            'participates_in_journeys' => true,
            'identity_keys' => ['email_hash', 'campaign_id', 'store_id'],
            'role' => 'both',
        ];
    }

    public static function getChannelLabel(): string
    {
        return 'Mailchimp';
    }

    public static function getProviderLabel(): string
    {
        return 'Mailchimp';
    }

    public static function getProviderName(): string
    {
        return 'mailchimp';
    }

    public static function getDefaultMaxWorkers(): int
    {
        return 2;
    }

    public static function getInstanceRules(): array
    {
        return [
            'history_months' => 6,
            'entities_sync' => 'entities',
            'recent_cron_hour' => 10,
            'recent_cron_minute' => 0,
        ];
    }

    public static function getChannelIcon(): string
    {
        return 'M';
    }

    public static function getPlatformEntityIdField(): string
    {
        return 'platform_id';
    }

    public static function getAggregationProfiles(): array
    {
        return [
            AggregationProfileTemplates::storeProfile(
                channel: 'mailchimp',
                key: 'mailchimp_commerce_and_campaigns',
                label: 'Mailchimp Commerce & Campaigns',
                overrides: [
                    'metric_definitions' => self::getEntityMetricDefinitions(),
                ]
            ),
        ];
    }

    /**
     * Declares verified entity-backed metrics for Mailchimp (commerce, customers, products, promotions, campaigns, events).
     */
    public static function getEntityMetricDefinitions(): array
    {
        $orderEntity = [
            'version' => 1,
            'producer' => 'catalog_entity@1',
            'entity_type' => 'orders',
            'query' => [
                'temporal_grains' => ['daily', 'monthly', 'lifetime'],
                'breakdowns' => ['store'],
                'dimensions' => ['store'],
                'filters' => ['store' => ['eq', 'in'], 'product' => ['eq', 'in']],
            ],
        ];
        $storeLifetime = [
            'version' => 1,
            'producer' => 'catalog_entity@1',
            'query' => [
                'temporal_grains' => ['lifetime'],
                'breakdowns' => ['store'],
                'dimensions' => ['store'],
                'filters' => ['store' => ['eq', 'in']],
            ],
        ];
        $eventQuery = [
            'version' => 1,
            'producer' => 'catalog_entity@1',
            'entity_type' => 'events',
            'query' => [
                'temporal_grains' => ['daily', 'monthly', 'lifetime'],
                'breakdowns' => ['action'],
                'dimensions' => ['action'],
                'filters' => [],
            ],
        ];

        return [
            // ── Orders (8) ──
            'orders.source_orders' => $orderEntity + [
                'measure' => 'order_count',
                'label' => 'Synced orders',
                'unit' => 'orders',
                'reducer' => 'sum',
            ],
            'orders.canonical_orders' => $orderEntity + [
                'measure' => 'canonical_order_count',
                'label' => 'Distinct canonical orders',
                'unit' => 'orders',
                'reducer' => 'count_distinct',
            ],
            'orders.identified_buyers' => $orderEntity + [
                'measure' => 'unique_customers',
                'label' => 'Unique buying customers',
                'unit' => 'buyers',
                'reducer' => 'count_distinct',
            ],
            'orders.order_revenue' => $orderEntity + [
                'measure' => 'revenue',
                'label' => 'Synced order total',
                'unit' => 'currency',
                'reducer' => 'sum',
            ],
            'orders.subtotal' => $orderEntity + [
                'measure' => 'subtotal',
                'label' => 'Order subtotal',
                'unit' => 'currency',
                'reducer' => 'sum',
            ],
            'orders.tax' => $orderEntity + [
                'measure' => 'total_tax',
                'label' => 'Order tax',
                'unit' => 'currency',
                'reducer' => 'sum',
            ],
            'orders.discount_amount' => $orderEntity + [
                'measure' => 'total_discount',
                'label' => 'Order discount amount',
                'unit' => 'currency',
                'reducer' => 'sum',
            ],
            'orders.average_order_value' => $orderEntity + [
                'measure' => 'aov',
                'label' => 'Average order value from synced orders',
                'unit' => 'currency_per_order',
                'reducer' => 'ratio_of_sums',
            ],

            // ── Stores (1) ──
            'orders.stores' => [
                'version' => 1,
                'producer' => 'catalog_entity@1',
                'entity_type' => 'stores',
                'measure' => 'store_count',
                'label' => 'Connected stores',
                'unit' => 'stores',
                'reducer' => 'count_distinct',
                'query' => [
                    'temporal_grains' => ['lifetime'],
                    'breakdowns' => ['currency'],
                    'dimensions' => ['currency'],
                    'filters' => [],
                ],
            ],

            // ── Customers (7) ──
            'customers.source_profiles' => $storeLifetime + [
                'entity_type' => 'customers',
                'measure' => 'customer_count',
                'label' => 'Customer profiles',
                'unit' => 'profiles',
                'reducer' => 'count_distinct',
            ],
            'customers.canonical_customers' => $storeLifetime + [
                'entity_type' => 'customers',
                'measure' => 'canonical_customer_count',
                'label' => 'Canonical customers',
                'unit' => 'people',
                'reducer' => 'count_distinct',
            ],
            'customers.customer_spend' => $storeLifetime + [
                'entity_type' => 'customers',
                'measure' => 'customer_ltv',
                'label' => 'Customer spend (LTV)',
                'unit' => 'currency',
                'reducer' => 'sum',
            ],
            'customers.revenue_per_customer' => $storeLifetime + [
                'entity_type' => 'customers',
                'measure' => 'avg_revenue_per_customer',
                'label' => 'Revenue per customer',
                'unit' => 'currency_per_customer',
                'reducer' => 'ratio_of_sums',
            ],
            'customers.repeat_buyers' => $storeLifetime + [
                'entity_type' => 'customers',
                'measure' => 'repeat_customer_count',
                'label' => 'Repeat buyers',
                'unit' => 'people',
                'reducer' => 'count_distinct',
            ],
            'customers.frequent_buyers' => $storeLifetime + [
                'entity_type' => 'customers',
                'measure' => 'high_frequency_customer_count',
                'label' => 'Frequent buyers',
                'unit' => 'people',
                'reducer' => 'count_distinct',
            ],
            'customers.repeat_buyer_share' => $storeLifetime + [
                'entity_type' => 'customers',
                'measure' => 'repeat_buyer_rate',
                'label' => 'Repeat buyer rate',
                'unit' => 'ratio',
                'reducer' => 'ratio_of_sums',
            ],

            // ── Products (5) ──
            'products.source_products' => $storeLifetime + [
                'entity_type' => 'products',
                'measure' => 'product_count',
                'label' => 'Synced products',
                'unit' => 'products',
                'reducer' => 'count_distinct',
            ],
            'products.canonical_products' => $storeLifetime + [
                'entity_type' => 'products',
                'measure' => 'canonical_product_count',
                'label' => 'Canonical products',
                'unit' => 'products',
                'reducer' => 'count_distinct',
            ],
            'products.mean_list_price' => $storeLifetime + [
                'entity_type' => 'products',
                'measure' => 'average_price',
                'label' => 'Average product price',
                'unit' => 'currency',
                'reducer' => 'avg',
            ],
            'products.min_list_price' => $storeLifetime + [
                'entity_type' => 'products',
                'measure' => 'min_price',
                'label' => 'Minimum product price',
                'unit' => 'currency',
                'reducer' => 'min',
            ],
            'products.max_list_price' => $storeLifetime + [
                'entity_type' => 'products',
                'measure' => 'max_price',
                'label' => 'Maximum product price',
                'unit' => 'currency',
                'reducer' => 'max',
            ],

            // ── Promotions (2) ──
            'promotions.codes' => $storeLifetime + [
                'entity_type' => 'discounts',
                'measure' => 'discount_count',
                'label' => 'Promo codes',
                'unit' => 'codes',
                'reducer' => 'count_distinct',
            ],
            'promotions.provider_usage_balance' => $storeLifetime + [
                'entity_type' => 'discounts',
                'measure' => 'total_usage',
                'label' => 'Promo code usage balance',
                'unit' => 'uses',
                'reducer' => 'sum',
            ],

            // ── Campaigns (1) ──
            'campaigns.records' => [
                'version' => 1,
                'producer' => 'catalog_entity@1',
                'entity_type' => 'campaigns',
                'measure' => 'campaign_count',
                'label' => 'Synced campaigns',
                'unit' => 'campaigns',
                'reducer' => 'count_distinct',
                'query' => [
                    'temporal_grains' => ['daily', 'monthly', 'lifetime'],
                    'breakdowns' => ['status'],
                    'dimensions' => ['status'],
                    'filters' => [],
                ],
            ],

            // ── Events (2) ──
            'events.occurrences' => $eventQuery + [
                'measure' => 'event_occurrence_count',
                'label' => 'Event occurrences',
                'unit' => 'events',
                'reducer' => 'sum',
            ],
            'events.observed_types' => $eventQuery + [
                'measure' => 'distinct_event_names',
                'label' => 'Distinct event types',
                'unit' => 'types',
                'reducer' => 'count_distinct',
            ],
        ];
    }

    public static function getEnvMapping(): array
    {
        return [
            'mailchimp' => [
                'MAILCHIMP_TOKEN_PATH' => 'token_path',
            ],
        ];
    }

    public function getUpdatableCredentials(): array
    {
        return ['accounts'];
    }

    public function getConfigSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'token_path' => ['type' => 'string'],
                'accounts' => ['type' => 'array'],
                'sync_carts' => ['type' => 'boolean', 'default' => false],
            ],
        ];
    }

    public function validateConfig(array $config): array
    {
        return $config;
    }

    public function updateConfiguration(array $newData, array $currentConfig): array
    {
        $selectedAudiences = $newData['assets']['audiences'] ?? [];

        if (empty($selectedAudiences) && isset($newData['type']) && $newData['type'] !== 'global') {
            $this->logger?->warning('Received empty audiences payload for Mailchimp, skipping update to prevent wipe.');

            return $currentConfig;
        }

        // Check if config uses the new nested structure (channels.mailchimp)
        $isNested = isset($currentConfig['channels']['mailchimp']);
        $targetConfig = $isNested ? $currentConfig['channels']['mailchimp'] : $currentConfig;

        // Merge fields
        $merged = array_merge($targetConfig, $newData);

        // Unpack audiences
        $merged['audiences'] = $selectedAudiences;
        unset($merged['assets']);

        if ($isNested) {
            $currentConfig['channels']['mailchimp'] = $merged;
            return $currentConfig;
        }

        return $merged;
    }

    public function validateAuthentication(): array
    {
        $auth = $this->authProvider instanceof MailchimpAuthProvider
            ? $this->authProvider
            : new MailchimpAuthProvider();

        $accounts = $auth->getAccounts();
        if (empty($accounts)) {
            return [
                'success' => false,
                'message' => 'No Mailchimp accounts configured.',
                'details' => [],
            ];
        }

        $report = $auth->validateAuthentication();
        $allValid = !empty($report) && !in_array(false, array_column($report, 'valid'), true);

        return [
            'success' => $allValid,
            'message' => $allValid ? 'All Mailchimp accounts authenticated successfully.' : 'One or more Mailchimp accounts failed authentication.',
            'details' => $report,
        ];
    }

    public function fetchAvailableAssets(bool $throwOnError = false): array
    {
        $auth = $this->authProvider instanceof MailchimpAuthProvider
            ? $this->authProvider
            : new MailchimpAuthProvider();

        $accounts = $auth->getAccounts();
        $assets = [];

        foreach ($accounts as $accountId => $acc) {
            if (!$acc['is_valid']) {
                continue;
            }
            try {
                $api = $this->getApi(['account_id' => $accountId]);
                $lists = $api->getListsInfo(count: 100);
                foreach ($lists['lists'] ?? [] as $list) {
                    $assets[] = [
                        'account_id' => $accountId,
                        'platform_id' => $list['id'],
                        'name' => $list['name'],
                        'type' => 'audience',
                    ];
                }
            } catch (Exception $e) {
                if ($throwOnError) {
                    throw $e;
                }
            }
        }

        return $assets;
    }

    public static function getChanneledAccounts(array $asset): array
    {
        $platformId = self::getChanneledAccountPlatformId($asset);

        if ($platformId === '') {
            return [];
        }

        $platformCreatedAt = self::getChanneledAccountPlatformCreatedAt($asset);

        return [
            [
                'platformId'        => $platformId,
                'platformCreatedAt' => $platformCreatedAt !== '' ? $platformCreatedAt : null,
                'name'              => self::getChanneledAccountName($asset),
                'type'              => self::getChanneledAccountType(),
                'enabled'           => filter_var($asset['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
                'data'              => self::getChanneledAccountData($asset),
            ]
        ];
    }

    public static function getChanneledAccountPlatformId(array $asset, ?string $key = null): string
    {
        return (string)($asset['platform_id'] ?? $asset['id'] ?? '');
    }

    public static function getChanneledAccountPlatformCreatedAt(array $asset, ?string $key = null): string
    {
        return (string)($asset['date_created'] ?? $asset['platformCreatedAt'] ?? '');
    }

    public static function getChanneledAccountName(array $asset, ?string $key = null): string
    {
        return (string)($asset['name'] ?? '');
    }

    public static function getChanneledAccountType(): string
    {
        return 'audience';
    }

    public static function getChanneledAccountData(array $asset, ?string $key = null): array
    {
        return is_array($asset['data'] ?? null) ? $asset['data'] : [];
    }

    public function getChannel(): string
    {
        return 'mailchimp';
    }

    public function setAuthProvider(AuthProviderInterface $provider): void
    {
        $this->authProvider = $provider;
    }

    public function getAuthProvider(): ?AuthProviderInterface
    {
        return $this->authProvider;
    }

    public function setDataProcessor(callable $processor): void
    {
        $this->dataProcessor = $processor;
    }

    public function getApi(array $config = []): MarketingApi
    {
        $auth = $this->authProvider instanceof MultiAccountAuthProviderInterface
            ? $this->authProvider
            : new MailchimpAuthProvider();

        $accountId = $config['account_id'] ?? ($auth instanceof MailchimpAuthProvider ? $auth->getActiveAccountId() : '');
        $credentials = $auth instanceof MultiAccountAuthProviderInterface ? $auth->getCredentialsForAccount($accountId) : null;

        $apiKey = $credentials['api_key'] ?? null;
        $accessToken = $credentials['access_token'] ?? null;
        $serverPrefix = $credentials['server_prefix'] ?? 'us1';

        return new MarketingApi(
            apiKey: $apiKey,
            serverPrefix: $serverPrefix,
            accessToken: $accessToken,
        );
    }

    public static function getCanonicalMetricDictionary(): array
    {
        return [
            'sends' => ['sends'],
            'opens' => ['opens_total'],
            'opens_standard' => ['opens_standard'],
            'opens_proxy' => ['opens_proxy'],
            'clicks' => ['clicks_total'],
            'clicks_unique' => ['clicks_unique'],
            'bounces' => ['bounces_total'],
            'bounces_hard' => ['bounces_hard'],
            'bounces_soft' => ['bounces_soft'],
            'unsubscribes' => ['unsubscribes'],
            'orders' => ['orders_count'],
            'revenue' => ['revenue'],
        ];
    }

    public static function getPreAggregationRules(): array
    {
        return [
            'campaign_engagement' => [
                'source_entity' => 'channeled_events',
                'scope_field' => 'campaign_id',
                'metrics' => [
                    'sends' => ['condition' => ['action' => 'send'], 'reducer' => 'count'],
                    'opens_total' => ['condition' => ['action' => 'open'], 'reducer' => 'count'],
                    'opens_unique_daily' => ['condition' => ['action' => 'open'], 'field' => 'identity_hash', 'reducer' => 'count_distinct'],
                    'opens_standard' => ['condition' => ['action' => 'open', 'is_proxy' => false], 'reducer' => 'count'],
                    'opens_proxy' => ['condition' => ['action' => 'open', 'is_proxy' => true], 'reducer' => 'count'],
                    'clicks_total' => ['condition' => ['action' => 'click'], 'reducer' => 'count', 'dimension_fields' => ['page' => 'url']],
                    'clicks_unique' => ['condition' => ['action' => 'click'], 'field' => 'identity_hash', 'reducer' => 'count_distinct', 'dimension_fields' => ['page' => 'url']],
                    'bounces_total' => ['condition' => ['action' => 'bounce'], 'reducer' => 'count'],
                    'bounces_hard' => ['condition' => ['action' => 'bounce', 'bounce_type' => 'hard'], 'reducer' => 'count'],
                    'bounces_soft' => ['condition' => ['action' => 'bounce', 'bounce_type' => 'soft'], 'reducer' => 'count'],
                    'unsubscribes' => ['condition' => ['action' => 'unsubscribe'], 'reducer' => 'count'],
                ],
                'attribution' => [
                    'identity_field' => 'identity_hash',
                    'timestamp_field' => 'timestamp',
                ],
            ],
            'store_conversions' => [
                'source_entity' => 'channeled_orders',
                'scope_field' => 'store_id',
                'identity_dimensions' => ['store_id' => 'store_platform_id', 'currency' => 'currency'],
                'identity_dimension_rules' => ['currency' => ['uppercase' => true, 'pattern' => '/^[A-Z]{3}$/D']],
                'account_platform_id_field' => 'audience_id',
                'require_source_date' => true,
                'record_identity_field' => 'store_order_key',
                'refresh_all_source_dates' => true,
                'required_fields' => ['total_amount'],
                'account_relationship' => [
                    'table' => 'channeled_stores', 'foreign_key' => 'channeled_store_id',
                    'account_column' => 'channeled_account_id',
                ],
                'metrics' => [
                    'orders_count' => ['field' => 'platform_id', 'reducer' => 'count_distinct'],
                    'revenue' => ['field' => 'total_amount', 'reducer' => 'sum'],
                ],
                'attribution' => [
                    'identity_field' => 'identity_hash',
                    'timestamp_field' => 'created_at',
                ],
            ],
        ];
    }

    public static function getDefaultAttributionWindowDays(): int
    {
        return 30;
    }

    /**
     * Executes Hierarchical Entity Synchronization (Audiences, Connected Stores, Campaigns, Folders, Templates, Links).
     */
    public function syncEntities(
        array $config = [],
        ?callable $shouldContinue = null
    ): Response {
        $auth = $this->authProvider instanceof MultiAccountAuthProviderInterface
            ? $this->authProvider
            : new MailchimpAuthProvider();

        $accounts = $auth->getAccounts();
        $this->logger?->info(sprintf("Starting Mailchimp entity sync across %d configured accounts...", count($accounts)));

        foreach ($accounts as $accountId => $accountDescriptor) {
            if ($shouldContinue && !$shouldContinue()) {
                throw new Exception("Entity sync aborted by orchestrator.");
            }

            if (!$accountDescriptor['is_valid']) {
                $this->logger?->warning("Skipping invalid Mailchimp account: " . $accountId);
                continue;
            }

            $api = $this->getApi(['account_id' => $accountId]);

            // 1. Sync Audiences (Lists) and their Members (Contacts/Customers)
            $api->getAllListsInfoAndProcess(function ($audiences) use ($api, $accountId, $shouldContinue, $config) {
                if ($shouldContinue && !$shouldContinue()) throw new Exception('Entity sync cancelled.');
                $audiences = array_values(array_filter($audiences, fn ($audience) => $this->audienceEnabled((string)$audience['id'], $config)));
                $collection = MailchimpConvert::audiences($audiences, $accountId);
                if ($this->dataProcessor && $collection->count() > 0) {
                    ($this->dataProcessor)($collection, 'account');
                }

                // Ingest list members for each enabled audience
                foreach ($audiences as $audience) {
                    if ($shouldContinue && !$shouldContinue()) throw new Exception('Entity sync cancelled.');
                    $listId = (string)($audience['id'] ?? '');
                    if ($listId === '') continue;

                    try {
                        $api->getAllListMembersInfoAndProcess(
                            callback: function (array $members) use ($listId, $accountId, $shouldContinue): void {
                                if ($shouldContinue && !$shouldContinue()) throw new Exception('Entity sync cancelled.');
                                $membersCollection = MailchimpConvert::listMembers($members, $listId, $accountId);
                                if ($this->dataProcessor && $membersCollection->count() > 0) {
                                    ($this->dataProcessor)($membersCollection, 'customer');
                                }
                            },
                            listId: $listId,
                            status: null, // fetch all statuses: subscribed, unsubscribed, cleaned, pending
                            batchSize: 1000
                        );
                    } catch (Exception $e) {
                        $this->logger?->warning("Failed syncing members for Mailchimp list {$listId}: " . $e->getMessage());
                    }
                }
            });

            // Stores and their children share a single verified source namespace.
            $this->syncCommerceEntities($api, (string)$accountId, $config, $shouldContinue);

            // 3. Sync Folders & Templates
            $api->getAllCampaignFoldersAndProcess(function ($folders) use ($accountId) {
                $collection = MailchimpConvert::folders($folders, $accountId);
                if ($this->dataProcessor && $collection->count() > 0) {
                    ($this->dataProcessor)($collection, 'folder');
                }
            });

            $api->getAllTemplatesAndProcess(function ($templates) use ($accountId) {
                $collection = MailchimpConvert::templates($templates, $accountId);
                if ($this->dataProcessor && $collection->count() > 0) {
                    ($this->dataProcessor)($collection, 'template');
                }
            });

            // 4. Sync Campaigns and their Tracked CTA Links (Regular & Automations)
            $api->getAllCampaignsAndProcess(function ($campaigns) use ($api, $accountId, $config) {
                $campaigns = array_values(array_filter($campaigns, fn ($campaign) => $this->audienceEnabled((string)($campaign['recipients']['list_id'] ?? ''), $config)));
                $campaignCollection = MailchimpConvert::campaigns($campaigns, $accountId);
                if ($this->dataProcessor && $campaignCollection->count() > 0) {
                    ($this->dataProcessor)($campaignCollection, 'campaign');
                }

                foreach ($campaigns as $camp) {
                    $campaignId = (string)($camp['id'] ?? '');
                    if (!empty($campaignId)) {
                        $api->getAllClickDetailsAndProcess($campaignId, function ($links) use ($campaignId, $accountId) {
                            $linksCollection = MailchimpConvert::links($links, $campaignId, $accountId);
                            if ($this->dataProcessor && $linksCollection->count() > 0) {
                                ($this->dataProcessor)($linksCollection, 'unit');
                            }
                        });
                    }
                }
            });

            // 5. Sync Classic Automations / Workflows if present
            try {
                $api->getAllAutomationsAndProcess(function ($automations) use ($api, $accountId, $config) {
                    // Normalize automations as campaigns
                    $normalized = [];
                    foreach ($automations as $auto) {
                        if (!$this->audienceEnabled((string)($auto['recipients']['list_id'] ?? ''), $config)) continue;
                        $auto['type'] = 'automation';
                        $auto['id'] = $auto['id'] ?? '';
                        $auto['settings'] = [
                            'title' => $auto['settings']['title'] ?? ($auto['id'] ?? ''),
                            'subject_line' => $auto['settings']['from_name'] ?? '',
                        ];
                        $auto['recipients'] = [
                            'list_id' => $auto['recipients']['list_id'] ?? null,
                        ];
                        $auto['emails_sent'] = $auto['emails_sent'] ?? 0;
                        $normalized[] = $auto;
                    }

                    $autoCollection = MailchimpConvert::campaigns($normalized, $accountId);
                    if ($this->dataProcessor && $autoCollection->count() > 0) {
                        ($this->dataProcessor)($autoCollection, 'campaign');
                    }
                });
            } catch (Exception $e) {
                $this->logger?->info("Note: automations endpoint skipped or not supported: " . $e->getMessage());
            }
        }

        return new Response(json_encode(['status' => 'success', 'message' => 'Mailchimp entities synced']), 200, ['Content-Type' => 'application/json']);
    }

    /**
     * Executes Atomic Event & Order Ingestion (Raw activity streams and connected store purchases).
     */
    public function sync(
        DateTime $startDate,
        DateTime $endDate,
        array $config = [],
        ?callable $shouldContinue = null,
        ?callable $identityMapper = null
    ): Response {
        if (!$this->dataProcessor) {
            throw new Exception("DataProcessor not set for MailchimpDriver");
        }

        if (($config['entity'] ?? null) === 'entities') {
            return $this->syncEntities($config, $shouldContinue);
        }

        $auth = $this->authProvider instanceof MultiAccountAuthProviderInterface
            ? $this->authProvider
            : new MailchimpAuthProvider();

        $accounts = $auth->getAccounts();
        $this->logger?->info(sprintf("Starting Mailchimp atomic activity sync across %d accounts (%s to %s)...", count($accounts), $startDate->format('Y-m-d'), $endDate->format('Y-m-d')));

        $sinceDate = $startDate->format('Y-m-d\TH:i:sP');

        foreach ($accounts as $accountId => $accountDescriptor) {
            if ($shouldContinue && !$shouldContinue()) {
                throw new Exception("Sync aborted by orchestrator.");
            }

            if (!$accountDescriptor['is_valid']) {
                continue;
            }

            $api = $this->getApi(['account_id' => $accountId]);

            // 1. Stream Campaign Activity Events
            $campaignsData = $api->getAllCampaigns();
            $startTimestamp = $startDate->getTimestamp();
            $endTimestamp = $endDate->getTimestamp();

            // Collect all campaign entities to process (regular, automated, RSS, etc.)
            $allCampaignsToSync = $campaignsData['campaigns'] ?? [];

            try {
                $automationsData = $api->getAllAutomations();
                foreach ($automationsData['automations'] ?? [] as $auto) {
                    $workflowId = (string)($auto['id'] ?? '');
                    if (!empty($workflowId)) {
                        // Ingest workflow emails as campaigns
                        $emailsResponse = $api->getAutomationEmails($workflowId);
                        foreach ($emailsResponse['emails'] ?? [] as $wEmail) {
                            $wEmail['type'] = 'automation';
                            $wEmail['recipients'] = [
                                'list_id' => $auto['recipients']['list_id'] ?? null,
                            ];
                            $allCampaignsToSync[] = $wEmail;
                        }
                    }
                }
            } catch (Exception $e) {
                // Not all accounts have automations permissions/endpoints
                $this->logger?->info("Automations activity stream skipped: " . $e->getMessage());
            }

            $allCampaignsToSync = array_values(array_filter($allCampaignsToSync,
                fn ($campaign) => $this->audienceEnabled((string)($campaign['recipients']['list_id'] ?? ''), $config)));

            // Ingest Campaign & Automation Entities into channeled_campaigns
            if (!empty($allCampaignsToSync)) {
                $campaignCollection = MailchimpConvert::campaigns($allCampaignsToSync, $accountId);
                if ($this->dataProcessor && $campaignCollection->count() > 0) {
                    ($this->dataProcessor)($campaignCollection, 'campaign');
                }
            }

            foreach ($allCampaignsToSync as $campaign) {
                if ($shouldContinue && !$shouldContinue()) {
                    throw new Exception("Sync aborted by orchestrator.");
                }

                $campaignId = (string)($campaign['id'] ?? '');
                if (empty($campaignId)) {
                    continue;
                }

                $listId = (string)($campaign['recipients']['list_id'] ?? $accountId);
                $campaignSendTime = (string)($campaign['send_time'] ?? ($campaign['create_time'] ?? ''));
                $campSendTs = !empty($campaignSendTime) ? strtotime($campaignSendTime) : 0;

                // Check if campaign was sent in this window, OR if send_time is absent/ongoing
                $campaignInWindow = ($campSendTs === 0 || ($campSendTs >= $startTimestamp && $campSendTs <= $endTimestamp));

                // 1a. Stream recipient engagement (opens, clicks, bounces)
                $api->getAllEmailActivityAndProcess($campaignId, function ($activity) use ($campaignId, $listId, $accountId, $shouldContinue) {
                    if ($shouldContinue && !$shouldContinue()) {
                        throw new Exception("Sync aborted by orchestrator.");
                    }
                    $events = MailchimpConvert::events($activity, $campaignId, $listId, $accountId);
                    if ($this->dataProcessor && $events->count() > 0) {
                        ($this->dataProcessor)($events, 'event');
                    }
                }, batchSize: 1000, since: $sinceDate);

                // 1b. Stream sent recipients only if the campaign was sent in this timeframe
                if ($campaignInWindow) {
                    $api->getAllSentToMembersAndProcess($campaignId, function ($sentMembers) use ($campaignId, $listId, $accountId, $campaignSendTime, $startTimestamp, $endTimestamp, $shouldContinue) {
                        if ($shouldContinue && !$shouldContinue()) {
                            throw new Exception("Sync aborted by orchestrator.");
                        }

                        // Filter sent members to window if their last_changed date is available
                        $filtered = array_filter($sentMembers, function ($m) use ($startTimestamp, $endTimestamp, $campaignSendTime) {
                            $memberTs = !empty($m['last_changed']) ? strtotime($m['last_changed']) : (!empty($campaignSendTime) ? strtotime($campaignSendTime) : 0);
                            return $memberTs === 0 || ($memberTs >= $startTimestamp && $memberTs <= $endTimestamp);
                        });

                        $events = MailchimpConvert::sentToEvents($filtered, $campaignId, $listId, $accountId, $campaignSendTime);
                        if ($this->dataProcessor && $events->count() > 0) {
                            ($this->dataProcessor)($events, 'event');
                        }
                    }, batchSize: 1000);
                }

                // 1c. Stream unsubscribed recipients
                if ($campaignInWindow) {
                    $api->getAllUnsubscribedMembersAndProcess($campaignId, function ($unsubMembers) use ($campaignId, $listId, $accountId, $campaignSendTime, $startTimestamp, $endTimestamp, $shouldContinue) {
                        if ($shouldContinue && !$shouldContinue()) {
                            throw new Exception("Sync aborted by orchestrator.");
                        }

                        $filtered = array_filter($unsubMembers, function ($m) use ($startTimestamp, $endTimestamp, $campaignSendTime) {
                            $memberTs = !empty($m['timestamp']) ? strtotime($m['timestamp']) : (!empty($campaignSendTime) ? strtotime($campaignSendTime) : 0);
                            return $memberTs === 0 || ($memberTs >= $startTimestamp && $memberTs <= $endTimestamp);
                        });

                        $events = MailchimpConvert::unsubscribeEvents($filtered, $campaignId, $listId, $accountId, $campaignSendTime);
                        if ($this->dataProcessor && $events->count() > 0) {
                            ($this->dataProcessor)($events, 'event');
                        }
                    }, batchSize: 1000);
                }
            }

            // Metric jobs may run before entity jobs: persist authoritative parents first.
            $commerceAudiencesLoaded = false;
            // Refresh all cached orders: late status/amount changes can affect old dates.
            $api->getAllEcommerceStoresAndProcess(function (array $stores) use ($api, $accountId, $config, $shouldContinue, &$commerceAudiencesLoaded): void {
                foreach ($stores as $store) {
                    if (!$this->audienceEnabled((string)($store['list_id'] ?? ''), $config)) continue;
                    if ($shouldContinue && !$shouldContinue()) throw new Exception('Order sync cancelled.');
                    if (!$commerceAudiencesLoaded) {
                        $api->getAllListsInfoAndProcess(function (array $audiences) use ($accountId, $config, $shouldContinue): void {
                            if ($shouldContinue && !$shouldContinue()) throw new Exception('Order sync cancelled.');
                            $audiences = array_filter($audiences, fn (array $audience): bool =>
                                $this->audienceEnabled((string)($audience['id'] ?? ''), $config));
                            if ($audiences) ($this->dataProcessor)(MailchimpConvert::audiences(array_values($audiences), (string)$accountId), 'account');
                        }, hasEcommerceStore: true);
                        $commerceAudiencesLoaded = true;
                    }
                    ($this->dataProcessor)(MailchimpConvert::stores([$store], (string)$accountId), 'store');
                    $api->getAllEcommerceOrdersAndProcess((string)$store['id'], function (array $orders) use ($store, $accountId, $shouldContinue): void {
                        if ($shouldContinue && !$shouldContinue()) throw new Exception('Order sync cancelled.');
                        $collection = MailchimpConvert::orders($orders, (string)$store['id'], (string)$accountId,
                            isset($store['list_id']) ? (string)$store['list_id'] : null, $store['currency_code'] ?? null);
                        if (!$collection->isEmpty()) ($this->dataProcessor)($collection, 'order');
                    }, shouldContinue: $shouldContinue);
                }
            }, shouldContinue: $shouldContinue);
        }

        return new Response(json_encode(['status' => 'success', 'message' => 'Mailchimp atomic events synced']), 200, ['Content-Type' => 'application/json']);
    }

    private function audienceEnabled(string $audienceId, array $config): bool
    {
        $channel = $config['channels']['mailchimp'] ?? $config;
        if (filter_var($channel['sync_paused_assets'][$audienceId] ?? false, FILTER_VALIDATE_BOOLEAN)) return false;
        if (!array_key_exists('audiences', $channel)) return true;
        $selected = (string)($config['account_id'] ?? '');
        if ($selected !== '') {
            foreach ($channel['audiences'] as $audience) {
                $id = is_array($audience) ? (string)($audience['id'] ?? '') : (string)$audience;
                if ($id === $selected && $audienceId !== $selected) return false;
            }
        }
        foreach ($channel['audiences'] as $audience) {
            $id = is_array($audience) ? (string)($audience['id'] ?? '') : (string)$audience;
            if ($id === $audienceId && (!is_array($audience) || filter_var($audience['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN))) return true;
        }
        return false;
    }

    private function syncCommerceEntities(MarketingApi $api, string $accountId, array $config, ?callable $shouldContinue): void
    {
        $api->getAllEcommerceStoresAndProcess(function (array $stores) use ($api, $accountId, $config, $shouldContinue): void {
            foreach ($stores as $store) {
                $storeId = (string)($store['id'] ?? '');
                $audience = isset($store['list_id']) ? (string)$store['list_id'] : null;
                if ($storeId === '' || !$this->audienceEnabled($audience ?? '', $config)) continue;
                if ($shouldContinue && !$shouldContinue()) throw new Exception('Commerce entity sync cancelled.');
                foreach (['getAllEcommerceProductsAndProcess', 'getAllEcommerceProductVariantsAndProcess', 'getAllEcommercePromoRulesAndProcess', 'getAllEcommercePromoCodes'] as $method) {
                    if (!method_exists($api, $method)) throw new Exception('Install the Mailchimp ecommerce SDK expansion before synchronizing stores.');
                }
                ($this->dataProcessor)(MailchimpConvert::stores([$store], $accountId), 'store');
                $api->getAllEcommerceProductsAndProcess($storeId, function (array $products) use ($api, $storeId, $accountId, $audience, $shouldContinue): void {
                    ($this->dataProcessor)(MailchimpConvert::products($products, $storeId, $accountId, $audience), 'product');
                    foreach ($products as $product) {
                        $api->getAllEcommerceProductVariantsAndProcess($storeId, (string)$product['id'],
                            function (array $variants) use ($product, $storeId, $accountId, $audience): void {
                                $product['variants'] = $variants;
                                ($this->dataProcessor)(MailchimpConvert::products([$product], $storeId, $accountId, $audience), 'product');
                            }, shouldContinue: $shouldContinue);
                    }
                }, shouldContinue: $shouldContinue);
                $api->getAllEcommerceCustomersAndProcess($storeId, function (array $customers) use ($storeId, $accountId, $audience): void {
                    ($this->dataProcessor)(MailchimpConvert::customers($customers, $storeId, $accountId, $audience), 'customer');
                }, shouldContinue: $shouldContinue);
                $api->getAllEcommercePromoRulesAndProcess($storeId, function (array $rules) use ($api, $storeId, $accountId, $audience, $shouldContinue): void {
                    foreach ($rules as &$rule) {
                        $rule['codes'] = [];
                        $api->getAllEcommercePromoCodesAndProcess($storeId, (string)$rule['id'],
                            static function (array $codes) use (&$rule): void {
                                array_push($rule['codes'], ...$codes);
                            }, shouldContinue: $shouldContinue);
                    }
                    unset($rule);
                    ($this->dataProcessor)(MailchimpConvert::promotions($rules, $storeId, $accountId, $audience), 'price_rule');
                }, shouldContinue: $shouldContinue);
                if (!empty(($config['channels']['mailchimp'] ?? $config)['sync_carts'])) {
                    $api->getAllEcommerceCartsAndProcess($storeId, function (array $carts) use ($storeId, $accountId, $audience): void {
                        ($this->dataProcessor)(MailchimpConvert::carts($carts, $storeId, $accountId, $audience), 'cart');
                    }, shouldContinue: $shouldContinue);
                }
            }
        }, shouldContinue: $shouldContinue);
    }
}
