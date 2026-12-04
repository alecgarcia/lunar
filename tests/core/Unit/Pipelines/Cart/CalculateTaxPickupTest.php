<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Lunar\Core\DataObjects\PriceValue;
use Lunar\Core\DataTypes\ShippingOption;
use Lunar\Core\Facades\ShippingManifest;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Channel;
use Lunar\Core\Models\Country;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\CustomerGroup;
use Lunar\Core\Models\Location;
use Lunar\Core\Models\Price;
use Lunar\Core\Models\ProductVariant;
use Lunar\Core\Models\State;
use Lunar\Core\Models\TaxClass;
use Lunar\Core\Models\TaxRate;
use Lunar\Core\Models\TaxRateAmount;
use Lunar\Core\Models\TaxZone;
use Lunar\Tests\Core\TestCase;

uses(TestCase::class);

uses(RefreshDatabase::class)->group('taxes');

beforeEach(function () {
    // The core suite fakes the tax driver; these assertions need real zones.
    Config::set('lunar.taxes.driver', 'system');

    Channel::factory()->create(['default' => true]);
    CustomerGroup::factory()->create(['default' => true]);
    $this->currency = Currency::factory()->create(['default' => true, 'decimal_places' => 2]);
    $this->taxClass = TaxClass::factory()->create(['default' => true]);
    $this->country = Country::factory()->create();

    // The variant factory brings its own default tax records, so make it first.
    $this->variant = pickupTaxVariant();
    TaxZone::query()->update(['default' => false, 'active' => false]);

    pickupTaxZone('Elsewhere', 'XX', 0, default: true);
    $this->storeZone = pickupTaxZone('Indiana', 'IN', 7);
    pickupTaxZone('Ohio', 'OH', 3);

    $this->location = Location::factory()->create([
        'accepts_pickup' => true,
        'line_one' => '1 Main St',
        'city' => 'Markle',
        'state' => 'Indiana',
        'postcode' => '46770',
        'country_id' => $this->country->id,
    ]);
});

function pickupTaxZone(string $state, string $code, int $percentage, bool $default = false): TaxZone
{
    $zone = TaxZone::factory()->create(['name' => $state, 'default' => $default, 'active' => true, 'zone_type' => $default ? 'country' : 'state']);

    if (! $default) {
        $zone->states()->create(['state_id' => State::factory()->create(['country_id' => test()->country->id, 'name' => $state, 'code' => $code])->id]);
    }

    TaxRateAmount::factory()->create([
        'tax_class_id' => test()->taxClass->id,
        'tax_rate_id' => TaxRate::factory()->create(['tax_zone_id' => $zone->id])->id,
        'percentage' => $percentage,
    ]);

    return $zone;
}

function pickupTaxVariant(): ProductVariant
{
    $variant = ProductVariant::factory()->create(['tax_class_id' => test()->taxClass->id]);

    Price::factory()->create([
        'price' => 1000,
        'min_quantity' => 1,
        'currency_id' => test()->currency->id,
        'priceable_type' => $variant->getMorphClass(),
        'priceable_id' => $variant->id,
    ]);

    return $variant;
}

function pickupTaxCart(?string $method = 'pickup'): Cart
{
    $cart = Cart::factory()->create(['currency_id' => test()->currency->id]);
    $cart->lines()->create([
        'purchasable_type' => test()->variant->getMorphClass(),
        'purchasable_id' => test()->variant->id,
        'quantity' => 1,
        'fulfilment_method' => $method,
    ]);

    $cart->pickupLocation()->associate(test()->location)->save();

    return $cart;
}

function ohioAddress(): array
{
    return [
        'first_name' => 'A', 'last_name' => 'B', 'line_one' => '1 High St', 'city' => 'Lima',
        'state' => 'Ohio', 'postcode' => '45801', 'country_id' => test()->country->id,
    ];
}

function pickupTaxTotal(Cart $cart): int
{
    return $cart->refresh()->recalculate()->taxTotal->value;
}

test('taxes a pickup line at the pickup location', function () {
    expect(pickupTaxTotal(pickupTaxCart()))->toBe(70);
});

test('ignores a shipping address left on a pickup cart', function () {
    $cart = pickupTaxCart();
    $cart->setShippingAddress(ohioAddress());

    expect(pickupTaxTotal($cart))->toBe(70);
});

test('taxes pickup and shipped lines of one cart separately', function () {
    $cart = pickupTaxCart();
    $cart->lines()->create([
        'purchasable_type' => $this->variant->getMorphClass(),
        'purchasable_id' => $this->variant->id,
        'quantity' => 1,
        'fulfilment_method' => 'shipping',
        'meta' => ['second' => true],
    ]);
    $cart->setShippingAddress(ohioAddress());

    expect(pickupTaxTotal($cart))->toBe(100);
});

test('treats a chosen pickup shipping option as pickup, including its fee', function () {
    ShippingManifest::addOption(new ShippingOption(
        name: 'Collect',
        description: 'Collect',
        identifier: 'COLLECT',
        price: new PriceValue(500, $this->currency),
        taxClass: $this->taxClass,
        pickupLocation: $this->location,
    ));

    $cart = pickupTaxCart(method: null);
    $cart->setShippingAddress([...ohioAddress(), 'shipping_option' => 'COLLECT']);

    expect(pickupTaxTotal($cart))->toBe(105);
});

test('lets a tax zone set on the cart win', function () {
    $cart = pickupTaxCart();
    $cart->setTaxZone(TaxZone::query()->where('name', 'Ohio')->sole());

    expect(pickupTaxTotal($cart))->toBe(30);
});

test('leaves shipped carts on the shipping address', function () {
    $cart = pickupTaxCart('shipping');
    $cart->setShippingAddress(ohioAddress());

    expect(pickupTaxTotal($cart))->toBe(30);
});

test('uses the shipping address when the location does not tax pickups', function () {
    $this->location->update(['taxes_pickup_orders' => false]);

    $cart = pickupTaxCart();
    $cart->setShippingAddress(ohioAddress());

    expect(pickupTaxTotal($cart))->toBe(30);
});

test('taxes pickups at a location unless told otherwise', function () {
    expect($this->location->fresh()->taxes_pickup_orders)->toBeTrue();
});
