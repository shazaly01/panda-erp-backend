<?php

declare(strict_types=1);

namespace Tests\Feature\Loyalty;

use App\Models\User;
use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Inventory\Models\Product;
use App\Modules\Inventory\Models\ProductStock;
use App\Modules\Inventory\Models\ProductUnit;
use App\Modules\Inventory\Models\Unit;
use App\Modules\Loyalty\Models\LoyaltySettings;
use App\Modules\Loyalty\Models\Member;
use App\Modules\Loyalty\Models\Offer;
use App\Modules\Loyalty\Models\Segment;
use App\Modules\Loyalty\Services\LoyaltyInstaller;
use App\Modules\Loyalty\Services\MemberService;
use App\Modules\Loyalty\Services\OfferService;
use App\Modules\Loyalty\Services\PointsLedger;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Kitchen\KitchenTestCase;

/**
 * سوبرماركت ببرنامج ولاء: الكولا بـ50 وتكلفتها 5، وكل 100 بنقطة، والنقطة بـ5
 */
abstract class LoyaltyTestCase extends KitchenTestCase
{
    protected Segment $families;
    protected Segment $companies;
    protected ProductUnit $carton;

    protected function setUp(): void
    {
        parent::setUp();

        config(['kitchen.enabled' => false, 'loyalty.enabled' => true]);

        foreach ([['214', AccountType::LIABILITY, AccountNature::Credit], ['61', AccountType::EXPENSE, AccountNature::Debit]] as [$code, $type, $nature]) {
            Account::create(['code' => $code, 'name' => $code, 'type' => $type, 'nature' => $nature, 'is_transactional' => false, 'is_active' => true, 'level' => 1]);
        }
        $this->artisan('loyalty:install')->assertSuccessful();

        LoyaltySettings::current()->update([
            'earn_amount' => 100, 'earn_points' => 1, 'point_value' => 5, 'max_redeem_percent' => 50, 'cost_center_id' => $this->restaurant->id,
        ]);
        $this->families = Segment::create(['name' => 'عائلات', 'is_active' => true]);
        $this->companies = Segment::create(['name' => 'شركات', 'is_active' => true]);

        ProductStock::where('product_id', $this->cola->id)->update(['quantity' => 1000]);
        $box = Unit::create(['name' => 'كرتون', 'symbol' => 'box', 'is_active' => true]);
        $this->carton = ProductUnit::create(['product_id' => $this->cola->id, 'unit_id' => $box->id, 'conversion_factor' => 12, 'is_base_unit' => false, 'is_purchase_unit' => true, 'is_sale_unit' => true]);
    }

    protected function member(string $phone = '0912345678', ?Segment $segment = null, string $name = 'سارة'): Member
    {
        return app(MemberService::class)->quickEnroll(['phone' => $phone, 'name' => $name, 'segment_id' => ($segment ?? $this->families)->id], $this->adminUser->id);
    }

    protected function offer(array $data): Offer
    {
        $offer = app(OfferService::class)->create($data + [
            'name' => 'عرض', 'type' => 'price', 'discount_type' => 'percentage', 'discount_value' => 10,
            'audience' => 'everyone', 'starts_at' => now()->subDay()->toDateTimeString(), 'targets' => [['product_id' => $this->cola->id]],
        ], $this->adminUser->id);
        $this->travel(1)->minutes();

        return $offer;
    }

    /** اشترِ $buy كولا والتالية هدية */
    protected function giftOffer(int $buy = 3, array $extra = []): Offer
    {
        return $this->offer($extra + [
            'name' => 'هدية كولا', 'type' => 'gift',
            'buy_items' => [['product_id' => $this->cola->id, 'quantity' => $buy]],
            'gift'      => ['product_id' => $this->cola->id, 'quantity' => 1],
        ]);
    }

    protected function line(float|int $quantity, ?Product $product = null, float $price = 50, array $extra = []): array
    {
        $product ??= $this->cola;

        return $extra + ['product_id' => $product->id, 'unit_id' => $this->piece->id, 'quantity' => $quantity, 'unit_price' => $price];
    }

    protected function quote(array $items, array $extra = []): array
    {
        $this->travel(1)->minutes();

        return $this->postJson('/api/loyalty/quote', ['items' => $items] + $extra)->assertOk()->json('data');
    }

    /**
     * رحلة الكاشير: يحسب السلة ثم يحصّلها بما حُسب
     */
    protected function checkout(array $items, array $extra = []): TestResponse
    {
        $quote = $this->quote($items, array_diff_key($extra, ['payments' => 1]));

        return $this->pay($this->priced($items, $quote), $extra + ['payments' => $this->cash($quote['totals']['total'])]);
    }

    protected function pay(array $items, array $extra = []): TestResponse
    {
        return $this->postJson('/api/sales/invoices/pos', $extra + ['shift_id' => $this->posShift->id, 'partner_id' => $this->customer->id, 'items' => $items]);
    }

    protected function priced(array $items, array $quote): array
    {
        return array_map(fn (array $item, array $priced): array => array_merge($item, $priced), $items, $quote['items']);
    }

    protected function cash(float $amount): array
    {
        return $amount > 0 ? [['payment_method' => 'on_account', 'amount' => $amount]] : [];
    }

    protected function points(Member $member): float
    {
        return app(PointsLedger::class)->balance($member->id);
    }

    protected function give(Member $member, float $points): void
    {
        app(PointsLedger::class)->adjust($member, $points, 'رصيد افتتاحي', $this->adminUser->id);
    }

    /** مشرف له صلاحية الموافقة ورمزه 1234 */
    protected function supervisor(): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo('loyalty.redemptions.approve');
        app(\App\Modules\Loyalty\Services\RedemptionService::class)->setPin($user, '1234', 'password');

        return $user;
    }

    protected function approval(User $supervisor, Member $member, float $amount, string $pin = '1234'): TestResponse
    {
        return $this->postJson('/api/loyalty/redemptions/approve', [
            'supervisor_id' => $supervisor->id, 'pin' => $pin, 'member_id' => $member->id, 'amount' => $amount,
        ]);
    }

    /** رصيد الالتزام دائن موجب، ورصيد المصروف مدين موجب */
    protected function liability(): float
    {
        return -$this->mapped(LoyaltyInstaller::LIABILITY_KEY);
    }

    protected function mapped(string $key): float
    {
        return round((float) Account::findOrFail(AccountMapping::where('key', $key)->value('account_id'))->getCurrentBalance(), 2);
    }
}
