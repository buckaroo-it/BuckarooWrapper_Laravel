<?php

use Buckaroo\Config\DefaultConfig;
use Buckaroo\Handlers\HMAC\Generator;
use Buckaroo\Laravel\Facades\Buckaroo;
use Buckaroo\Laravel\Tests\Support\BuckarooMockRequest;
use Buckaroo\Laravel\Tests\TestCase;
use Buckaroo\PaymentMethods\PaymentFacade;
use Buckaroo\Resources\Constants\Endpoints;

it('builds the SDK client from the package config', function () {
    $config = Buckaroo::api()->getClientConfig();

    expect($config->websiteKey())->toBe(TestCase::WEBSITE_KEY);
    expect($config->secretKey())->toBe(TestCase::SECRET_KEY);
    expect($config->isLiveMode())->toBeFalse();
});

it('can be pointed at another account', function () {
    $config = new DefaultConfig('other-website-key', 'other-secret-key', 'live');

    Buckaroo::api()->setBuckarooClient($config);

    expect(Buckaroo::api()->getClientConfig())->toBe($config);
    expect(Buckaroo::api()->validateBody($this->helpers->pushPayloadFormData([], 'other-secret-key')))->toBeTrue();
});

it('forwards SDK calls to the Buckaroo client', function () {
    expect(Buckaroo::api()->method('ideal'))->toBeInstanceOf(PaymentFacade::class);
});

it('rejects calls the SDK client does not have', function () {
    Buckaroo::api()->refundEverything();
})->throws(BadMethodCallException::class, 'Method refundEverything does not exist.');

it('accepts a correctly signed form reply', function () {
    expect(Buckaroo::api()->validateBody($this->helpers->pushPayloadFormData()))->toBeTrue();
});

it('rejects a form reply signed with another secret', function () {
    expect(Buckaroo::api()->validateBody($this->helpers->pushPayloadFormData([], 'another-secret')))->toBeFalse();
});

it('accepts a form reply whose empty signed value arrives as null', function () {
    $payload = $this->helpers->pushPayloadFormData(['brq_customer_name' => '']);
    $payload['brq_customer_name'] = null;

    expect(Buckaroo::api()->validateBody($payload))->toBeTrue();
});

it('rejects a form reply whose filled signed value arrives as null', function () {
    $payload = $this->helpers->pushPayloadFormData(['brq_customer_name' => 'J. de Vries']);
    $payload['brq_customer_name'] = null;

    expect(Buckaroo::api()->validateBody($payload))->toBeFalse();
});

it('rejects a signed value that contains a field assignment', function (string $field, string $value) {
    expect(Buckaroo::api()->validateBody($this->helpers->pushPayloadFormData([$field => $value])))->toBeFalse();
})->with([
    'custom parameter, mixed case' => ['cust_reference', 'BRQ_StatusCode=190'],
    'html-encoded equals sign' => ['brq_customer_name', 'A brq_statuscode&#61;190'],
    'upper-case field name' => ['ADD_note', 'add_x=1'],
]);

it('accepts equals signs in values that are not a field assignment', function (string $field, string $value) {
    expect(Buckaroo::api()->validateBody($this->helpers->pushPayloadFormData([$field => $value])))->toBeTrue();
})->with([
    'name with an equals sign' => ['brq_customer_name', 'J. de Vries = buyer'],
    'prefix without equals sign' => ['brq_description', 'Order 42 brq_ promo'],
    'url with a query string' => ['add_returnurl', 'https://shop.test/return?a=b&c=d'],
    'buckaroo redirect url' => ['brq_redirect_url', 'https://checkout.buckaroo.nl/html/redirect.ashx?r=ABC123&s=1'],
]);

it('ignores a field assignment in fields that are not signed', function () {
    expect(Buckaroo::api()->validateBody($this->helpers->pushPayloadFormData() + ['note' => 'brq_statuscode=490']))->toBeTrue();
});

it('validates a JSON reply by its HMAC header only', function () {
    $payload = [
        'Transaction' => [
            'Key' => 'TX1',
            'Status' => ['Code' => ['Code' => 190]],
            'Description' => 'Order 42',
        ],
    ];
    $url = 'https://shop.test/buckaroo/push';
    $header = 'hmac ' . (new Generator(Buckaroo::api()->getClientConfig(), $payload, $url))->generate();

    expect(Buckaroo::api()->validateBody($payload, $header, $url))->toBeTrue();
    expect(Buckaroo::api()->validateBody($payload, 'hmac ' . TestCase::WEBSITE_KEY . ':wrong:nonce:1', $url))->toBeFalse();
});

it('refuses every reply while the secret is blank', function () {
    Buckaroo::api()->setBuckarooClient(TestCase::WEBSITE_KEY, '   ', 'test');
    $payload = $this->helpers->pushPayloadFormData([], '');

    expect(Buckaroo::api()->validateBody($payload))->toBeFalse();
});

it('resolves without credentials and refuses every reply', function () {
    $this->helpers->useDefaultPackageConfig();

    expect(Buckaroo::api()->getClientConfig())->toBeNull();
    expect(Buckaroo::api()->validateBody($this->helpers->pushPayloadFormData([], '')))->toBeFalse();
});

it('names the missing credentials when the API is called without them', function () {
    $this->helpers->useDefaultPackageConfig();

    Buckaroo::api()->method('ideal');
})->throws(RuntimeException::class, 'Set BPE_WEBSITE_KEY and BPE_SECRET_KEY');

it('confirms credentials that Buckaroo accepts', function () {
    $this->helpers->mockBuckaroo()->mockTransportRequests([
        BuckarooMockRequest::json('GET', Endpoints::TEST . 'json/Transaction/Specification/ideal?serviceVersion=2', []),
    ]);

    expect(Buckaroo::api()->confirmCredential())->toBeTrue();
    $this->helpers->mockBuckaroo()->assertAllConsumed();
});

it('rejects credentials that Buckaroo refuses', function () {
    $this->helpers->mockBuckaroo()->mockTransportRequests([
        BuckarooMockRequest::json('GET', '*/json/Transaction/Specification/ideal*', ['Message' => 'Unauthorized'], 401),
    ]);

    expect(Buckaroo::api()->confirmCredential())->toBeFalse();
});
