<?php

namespace Buckaroo\Laravel\Wrappers;

use BadMethodCallException;
use Buckaroo\BuckarooClient as BaseBuckarooClient;
use Buckaroo\Config\Config;
use Buckaroo\Handlers\Reply\ReplyHandler;
use Illuminate\Contracts\Config\Repository;
use RuntimeException;

class BuckarooClient
{
    protected Repository $config;
    protected ?BaseBuckarooClient $buckarooClient = null;

    public function __construct(Repository $config)
    {
        $this->config = $config;

        // The SDK refuses empty credentials, so the client is only built once both are set.
        if (filled($this->config->get('buckaroo.website_key')) && filled($this->config->get('buckaroo.secret_key'))) {
            $this->setBuckarooClient(
                $this->config->get('buckaroo.website_key'),
                $this->config->get('buckaroo.secret_key'),
                $this->config->get('buckaroo.mode')
            );
        }
    }

    public function setBuckarooClient(string|Config $websiteKey, ?string $secretKey = null, ?string $mode = null): static
    {
        $this->buckarooClient = new BaseBuckarooClient($websiteKey, $secretKey, $mode);

        return $this;
    }

    public function getClientConfig(): ?Config
    {
        return $this->buckarooClient?->client()->config();
    }

    public function client()
    {
        return $this->buckarooClient;
    }

    public function validateBody(array|string $payload, $authHeader = '', $url = ''): bool
    {
        if (blank($this->getClientConfig()?->secretKey())) {
            return false;
        }

        $replyHandler = new ReplyHandler(
            $this->getClientConfig(),
            is_array($payload) ? $this->restoreEmptyFormValues($payload) : $payload,
            $authHeader ?? '',
            $url
        );

        return $replyHandler->validate()->isValid();
    }

    /**
     * Laravel turns empty form fields into null, while Buckaroo signed them as empty strings.
     */
    protected function restoreEmptyFormValues(array $payload): array
    {
        if (array_key_exists('Transaction', $payload) || array_key_exists('DataRequest', $payload)) {
            return $payload;
        }

        return array_map(fn ($value) => $value ?? '', $payload);
    }

    public function __call($name, $arguments)
    {
        if (!method_exists(BaseBuckarooClient::class, $name)) {
            throw new BadMethodCallException("Method {$name} does not exist.");
        }

        if (!$this->buckarooClient) {
            throw new RuntimeException('Buckaroo credentials are missing. Set BPE_WEBSITE_KEY and BPE_SECRET_KEY.');
        }

        return $this->buckarooClient->{$name}(...$arguments);
    }
}
