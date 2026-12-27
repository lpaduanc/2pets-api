<?php

namespace App\Services\Demo;

use App\Enums\FinancialEntryStatus;
use App\Enums\FinancialNature;
use App\Enums\PaymentMethodKind;
use App\Enums\ProductPurpose;
use App\Enums\StockMovementType;
use App\Models\CashRegister;
use App\Models\FinancialAccount;
use App\Models\FinancialEntry;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\User;
use App\Services\Commercial\CashRegisterService;
use App\Services\Commercial\SaleService;
use App\Services\Finance\FinancialCategoryProvisioner;
use App\Services\Stock\StockService;
use App\Support\BusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * O balcão da demonstração. Vende pelos services de verdade, com o relógio posto na data da venda:
 * caixa, taxa de cartão, estoque e DRE saem coerentes entre si, o que um INSERT direto não daria.
 */
final class ClinicDemoCounter
{
    private const PRODUCT_SALE_PERCENT = 22;

    private const OPENING_STOCK = 2000;

    /** forma => peso */
    private const PAYMENT_WEIGHTS = [PaymentMethodKind::PIX->value => 45, PaymentMethodKind::CREDIT_CARD->value => 30, PaymentMethodKind::DEBIT_CARD->value => 17, PaymentMethodKind::CASH->value => 8];

    private User $operator;

    private ?CashRegister $register = null;

    private string $registerWeek = '';

    /** @var Collection<string, PaymentMethod> */
    private Collection $methods;

    /** @var list<Product> */
    private array $products = [];

    private ?FinancialAccount $account = null;

    public function __construct(
        private readonly SaleService $sales,
        private readonly CashRegisterService $registers,
        private readonly StockService $stock,
        private readonly FinancialCategoryProvisioner $categories,
    ) {}

    /** @param  Collection<int, OrganizationMember>  $team */
    public function start(Organization $clinic, Collection $team, CarbonImmutable $firstMonth): void
    {
        // Quem já está com caixa aberto fica de fora: o movimento fictício não pode entrar nele.
        $this->operator = $team->reverse()->map(fn (OrganizationMember $member): User => $member->user)
            ->first(fn (User $user): bool => $this->registers->currentFor($user) === null)
            ?? abort(422, 'Toda a equipe está com caixa aberto; feche um antes de criar a demonstração.');
        $this->methods = PaymentMethod::query()->where('organization_id', $clinic->id)->active()->get()->keyBy(fn (PaymentMethod $method): string => $method->kind->value);
        $this->account = FinancialAccount::query()->where('organization_id', $clinic->id)->where('active', true)->orderBy('id')->first();

        $this->createExpenses($clinic, $firstMonth);
        Carbon::setTestNow($firstMonth->setTime(11, 0));
        $this->products = array_map(fn (array $row, int $index): Product => $this->createProduct($clinic, $row, $index), ClinicDemoHistory::PRODUCTS, array_keys(ClinicDemoHistory::PRODUCTS));
        Carbon::setTestNow();
    }

    /** @param  array<string, mixed>  $appointment */
    public function sell(array $appointment): void
    {
        $soldAt = BusinessClock::instantOf($appointment['start']->addMinutes((int) $appointment['duration'] + 5))->min(CarbonImmutable::now('UTC'));
        Carbon::setTestNow($soldAt);
        $this->ensureRegister($soldAt);

        $sale = $this->sales->create($this->operator, ['client_id' => $appointment['client_id'], 'pet_id' => $appointment['pet_id'], 'notes' => ClinicDemoHistory::NOTE]);
        $this->sales->addItem($sale, $this->operator, [
            'sellable_type' => 'service', 'sellable_id' => $appointment['service_id'],
            'appointment_id' => $appointment['id'], 'staff_id' => $appointment['member_id'],
        ]);

        if (mt_rand(1, 100) <= self::PRODUCT_SALE_PERCENT) {
            $product = $this->products[mt_rand(0, count($this->products) - 1)];
            $this->sales->addItem($sale, $this->operator, ['sellable_type' => 'product', 'sellable_id' => $product->id]);
        }

        $sale->refresh();
        $this->sales->registerReceipt($sale, $this->operator, $this->payment((string) $sale->total));
        Carbon::setTestNow();
    }

    public function finish(): void
    {
        $this->closeRegister();

        foreach ($this->products as $index => $product) {
            $this->stock->adjustTo($product, ClinicDemoHistory::PRODUCTS[$index][3], ['notes' => ClinicDemoHistory::NOTE]);
        }
    }

    /** Um caixa por semana, conferido sem diferença. */
    private function ensureRegister(CarbonImmutable $soldAt): void
    {
        $week = $soldAt->format('o-W');

        if ($week === $this->registerWeek) {
            return;
        }

        $this->closeRegister();
        $this->register = $this->registers->open($this->operator, 0, 'Caixa de demonstração', ClinicDemoHistory::NOTE);
        $this->registerWeek = $week;
    }

    private function closeRegister(): void
    {
        if ($this->register === null) {
            return;
        }

        $this->register->load('movements.paymentMethod');
        $this->registers->close($this->register, $this->operator, $this->register->expectedByPaymentMethod());
        $this->register = null;
    }

    /** @return array<string, mixed> */
    private function payment(string $total): array
    {
        $kinds = array_intersect_key(self::PAYMENT_WEIGHTS, $this->methods->all());
        $draw = mt_rand(1, array_sum($kinds));
        $chosen = array_key_last($kinds);

        foreach ($kinds as $kind => $weight) {
            $draw -= $weight;

            if ($draw <= 0) {
                $chosen = $kind;
                break;
            }
        }

        $isCredit = $chosen === PaymentMethodKind::CREDIT_CARD->value;

        return [
            'payment_method_id' => $this->methods->get($chosen)->id, 'amount' => $total,
            'account_id' => $chosen === PaymentMethodKind::CASH->value ? null : $this->account?->id,
            'installments' => $isCredit && (float) $total >= 300 ? 3 : 1,
        ] + ($isCredit ? ['card_brand' => 'visa'] : []);
    }

    /** @param  array{0: string, 1: float, 2: float, 3: int, 4: int}  $row */
    private function createProduct(Organization $clinic, array $row, int $index): Product
    {
        [$name, $price, $cost, , $minimum] = $row;
        $product = Product::create([
            'organization_id' => $clinic->id, 'professional_id' => $this->operator->id, 'name' => $name,
            'sku' => ClinicDemoHistory::SKU_PREFIX.($index + 1), 'price' => $price, 'min_stock' => $minimum, 'unit_of_sale' => 'UN',
            'purpose' => ProductPurpose::RESALE, 'controls_stock' => true, 'is_active' => true, 'stock_quantity' => 0,
        ]);
        $this->stock->in($product, StockMovementType::OPENING_BALANCE, self::OPENING_STOCK, ['unit_cost' => $cost, 'notes' => ClinicDemoHistory::NOTE]);

        return $product->refresh();
    }

    private function createExpenses(Organization $clinic, CarbonImmutable $firstMonth): void
    {
        $category = $this->categories->systemCategory($this->operator, FinancialNature::EXPENSE, 'Despesas operacionais', 'Custos e despesas');

        $today = BusinessClock::today();

        for ($month = $firstMonth; $month->lessThanOrEqualTo($today); $month = $month->addMonth()) {
            foreach (ClinicDemoHistory::MONTHLY_EXPENSES as [$description, $amount, $day]) {
                $due = $month->addDays($day - 1);

                if ($due->lessThanOrEqualTo($today)) {
                    $this->storeExpense($clinic, $category->id, $description, $amount, $due);
                }
            }
        }
    }

    private function storeExpense(Organization $clinic, int $categoryId, string $description, float $amount, CarbonImmutable $due): void
    {
        FinancialEntry::create([
            'organization_id' => $clinic->id, 'professional_id' => $this->operator->id, 'financial_category_id' => $categoryId,
            'account_id' => $this->account?->id, 'description' => $description, 'nature' => FinancialNature::EXPENSE,
            'due_date' => $due->toDateString(), 'accrual_date' => $due->toDateString(), 'amount' => $amount, 'net_amount' => $amount,
            'paid_at' => $due->setTime(15, 0), 'paid_amount' => $amount, 'status' => FinancialEntryStatus::PAID,
            'reference_type' => 'manual', 'notes' => ClinicDemoHistory::NOTE, 'created_by' => $this->operator->id,
        ]);
    }
}
