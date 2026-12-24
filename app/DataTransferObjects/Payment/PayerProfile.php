<?php

namespace App\DataTransferObjects\Payment;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * O tutor como pagador no gateway: documento só com dígitos (CPF ou CNPJ, omitido se faltar) e
 * endereço, que o boleto registrado exige completo.
 */
final readonly class PayerProfile
{
    private const CPF_LENGTH = 11;

    private const CNPJ_LENGTH = 14;

    private const ZIP_CODE_LENGTH = 8;

    private const NO_NUMBER = 'S/N';

    /**
     * @param  array{type: string, number: string}|null  $identification
     * @param  array<string, string>|null  $address
     */
    private function __construct(
        public string $email,
        public string $name,
        public ?array $identification,
        public ?array $address,
    ) {}

    public static function fromUser(User $user): self
    {
        return new self(
            (string) $user->email,
            Str::squish((string) $user->name),
            self::identify($user->cpf, 'CPF', self::CPF_LENGTH) ?? self::identify($user->cnpj, 'CNPJ', self::CNPJ_LENGTH),
            self::completeAddress($user),
        );
    }

    /** Boleto registrado exige documento e endereço completo do pagador. */
    public function canPayBoleto(): bool
    {
        return $this->identification !== null && $this->address !== null;
    }

    /** @return array{email: string, first_name: string, last_name: string, identification: ?array{type: string, number: string}, address: ?array<string, string>} */
    public function toArray(): array
    {
        return [
            'email' => $this->email,
            'first_name' => Str::before($this->name, ' '),
            'last_name' => str_contains($this->name, ' ') ? Str::after($this->name, ' ') : '',
            'identification' => $this->identification,
            'address' => $this->address,
        ];
    }

    /** @return array{type: string, number: string}|null */
    private static function identify(?string $document, string $type, int $length): ?array
    {
        $digits = self::digits($document);

        return strlen($digits) === $length ? ['type' => $type, 'number' => $digits] : null;
    }

    /** @return array<string, string>|null */
    private static function completeAddress(User $user): ?array
    {
        $address = array_map(static fn (?string $value): string => trim((string) $value), [
            'zip_code' => self::digits($user->zip_code),
            'street_name' => $user->address,
            'street_number' => trim((string) $user->number) ?: self::NO_NUMBER,
            'neighborhood' => $user->neighborhood,
            'city' => $user->city,
            'federal_unit' => mb_strtoupper(trim((string) $user->state)),
        ]);

        $isComplete = ! in_array('', $address, true)
            && strlen($address['zip_code']) === self::ZIP_CODE_LENGTH
            && preg_match('/^[A-Z]{2}$/', $address['federal_unit']) === 1;

        return $isComplete ? $address : null;
    }

    private static function digits(?string $value): string
    {
        return (string) preg_replace('/\D/', '', (string) $value);
    }
}
