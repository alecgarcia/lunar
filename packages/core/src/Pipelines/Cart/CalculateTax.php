<?php

namespace Lunar\Core\Pipelines\Cart;

use Closure;
use Lunar\Core\Contracts\Actions\Fulfilment\ResolvesCartFulfilment;
use Lunar\Core\DataObjects\PriceValue;
use Lunar\Core\DataTypes\ShippingOption;
use Lunar\Core\Drivers\FulfilmentMethods\Pickup;
use Lunar\Core\Facades\ShippingManifest;
use Lunar\Core\Facades\Taxes;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\CartAddress;
use Lunar\Core\Models\Location;
use Lunar\Core\ValueObjects\Cart\TaxBreakdown;
use Lunar\Core\ValueObjects\Cart\TaxBreakdownAmount;

class CalculateTax
{
    /**
     * Called just before cart totals are calculated.
     *
     * @param  Closure(Cart):mixed  $next
     */
    public function handle(Cart $cart, Closure $next): mixed
    {
        /** @var Cart $cart */
        $taxBreakDownAmounts = collect();

        $shippingOption = $cart->shippingOptionOverride ?: ShippingManifest::getShippingOption($cart);

        $fulfilment = app(ResolvesCartFulfilment::class)->execute($cart, withShippingOption: false);
        $pickupAddress = $this->pickupAddress($cart, $shippingOption);

        foreach ($cart->lines as $cartLine) {
            $subTotal = $cartLine->subTotalDiscounted ?: $cartLine->subTotal;

            // The option is not given to the resolver, which would recalculate the cart.
            $method = $fulfilment->forLine($cartLine)?->getKey()
                ?? ($shippingOption?->isPickup() && $cartLine->purchasable->isShippable() ? Pickup::KEY : null);

            $address = $method === Pickup::KEY && $pickupAddress ? $pickupAddress : $cart->shippingAddress;

            $taxBreakDownResult = Taxes::setShippingAddress($address)
                ->setBillingAddress($cart->billingAddress)
                ->setCurrency($cart->currency)
                ->setPurchasable($cartLine->purchasable)
                ->setCartLine($cartLine)
                ->setTaxZone($cart->taxZone)
                ->getBreakdown($subTotal->value);

            $taxBreakDownAmounts = $taxBreakDownAmounts->merge(
                $taxBreakDownResult->amounts
            );

            $taxAmount = PriceValue::sum($taxBreakDownResult->amounts->pluck('price'), $cart->currency);

            $cartLine->taxBreakdown = $taxBreakDownResult;

            $cart->taxTotal = $taxAmount;
            $cartLine->taxAmount = $taxAmount;

            $cartLine->total = prices_inc_tax()
                ? $subTotal
                : $subTotal->add($taxAmount);
        }

        $taxBreakDown = new TaxBreakdown($taxBreakDownAmounts);

        $taxTotal = PriceValue::sum($cart->lines->pluck('taxAmount'), $cart->currency);
        $taxBreakDownAmounts = $taxBreakDown->amounts->filter()->flatten();

        if ($shippingOption) {
            $shippingSubTotal = PriceValue::sum($cart->shippingBreakdown->items->pluck('price'), $cart->currency);

            $shippingTax = Taxes::setShippingAddress(
                $shippingOption->isPickup() && $pickupAddress ? $pickupAddress : $cart->shippingAddress
            )
                ->setCurrency($cart->currency)
                ->setPurchasable($shippingOption)
                ->setTaxZone($cart->taxZone)
                ->getBreakdown($shippingSubTotal->value);

            $shippingTaxTotal = PriceValue::sum($shippingTax->amounts->pluck('price'), $cart->currency);

            $cart->shippingTaxTotal = $shippingTaxTotal;
            $taxTotal = $taxTotal->add($shippingTaxTotal);

            $taxBreakDownAmounts = $taxBreakDownAmounts->merge(
                $shippingTax->amounts
            );

            $shippingTotal = prices_inc_tax()
                ? $shippingSubTotal
                : $shippingSubTotal->add($shippingTaxTotal);

            $cart->shippingTotal = $shippingTotal;

            if ($cart->shippingAddress && ! $cart->shippingOptionOverride) {
                $cart->shippingAddress->taxBreakdown = $shippingTax;
                $cart->shippingAddress->shippingTaxTotal = $shippingTaxTotal;
                $cart->shippingAddress->shippingTotal = $shippingTotal;
            }
        }

        $cart->taxTotal = $taxTotal;

        // Need to include shipping tax breakdown...
        $cart->taxBreakdown = new TaxBreakdown(
            $taxBreakDownAmounts->groupBy('identifier')->map(function ($amounts) use ($cart) {
                return new TaxBreakdownAmount(
                    price: PriceValue::sum($amounts->pluck('price'), $cart->currency),
                    percentage: $amounts->first()->percentage,
                    description: $amounts->first()->description,
                    identifier: $amounts->first()->identifier
                );
            })
        );

        return $next($cart);
    }

    /**
     * Where goods collected from the cart's pickup location are handed over,
     * or null when the location does not tax pickups or has no address to tax.
     */
    protected function pickupAddress(Cart $cart, ?ShippingOption $shippingOption): ?CartAddress
    {
        $location = collect([$cart->loadMissing('pickupLocation')->pickupLocation, $shippingOption?->pickupLocation])
            ->first(fn (?Location $location) => $location?->accepts_pickup) ?? Location::defaultPickup();

        if (! $location?->taxes_pickup_orders || ! $location->country_id) {
            return null;
        }

        return new CartAddress($location->only(['line_one', 'city', 'state', 'postcode', 'country_id']));
    }
}
