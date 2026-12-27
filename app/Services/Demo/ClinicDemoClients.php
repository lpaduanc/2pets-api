<?php

namespace App\Services\Demo;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Tutores e pets fictícios, cada um com o mês em que chega e o mês em que deixa de voltar — é o
 * que dá "clientes novos" e "sem retorno" de verdade para a tela contar.
 */
final class ClinicDemoClients
{
    /** @return list<array{id: int, pet_id: int, from: int, until: int}> */
    public function create(Organization $clinic, CarbonImmutable $firstMonth): array
    {
        // Senha aleatória e igual para todos: ninguém entra com estas contas, e um bcrypt por
        // cliente levaria a maior parte do tempo do comando.
        $password = Hash::make(Str::random(40));
        $lastMonth = count(ClinicDemoHistory::MONTHLY_APPOINTMENTS) - 1;

        return array_map(function (int $index) use ($clinic, $firstMonth, $password, $lastMonth): array {
            $from = $index < 50 ? 0 : 1 + intdiv(($index - 50) * $lastMonth, ClinicDemoHistory::CLIENTS - 50);
            $leaves = $index % 4 === 0 && $from <= $lastMonth - 7;
            $userId = $this->insertTutor($clinic, $index, $password, $firstMonth->addMonths($from));

            return ['id' => $userId, 'pet_id' => $this->insertPet($userId, $index), 'from' => $from, 'until' => $leaves ? $from + 2 : $lastMonth + 1];
        }, range(0, ClinicDemoHistory::CLIENTS - 1));
    }

    private function insertTutor(Organization $clinic, int $index, string $password, CarbonImmutable $since): int
    {
        $first = ClinicDemoHistory::FIRST_NAMES[$index % count(ClinicDemoHistory::FIRST_NAMES)];
        $last = ClinicDemoHistory::LAST_NAMES[intdiv($index, count(ClinicDemoHistory::FIRST_NAMES)) % count(ClinicDemoHistory::LAST_NAMES)];

        return DB::table('users')->insertGetId([
            'name' => "{$first} {$last}",
            'email' => sprintf('cliente%03d.org%d@%s', $index + 1, $clinic->id, ClinicDemoHistory::EMAIL_DOMAIN),
            'password' => $password,
            'role' => 'tutor',
            'created_at' => $since,
            'updated_at' => $since,
        ]);
    }

    private function insertPet(int $userId, int $index): int
    {
        [$name, $species, $breed] = ClinicDemoHistory::PETS[$index % count(ClinicDemoHistory::PETS)];

        // `insertGetId` não passa pelo model, que é quem gera o `public_id`.
        return DB::table('pets')->insertGetId([
            'user_id' => $userId, 'name' => $name, 'species' => $species, 'breed' => $breed,
            'birth_date' => now()->subMonths(8 + $index % 110)->toDateString(),
            'gender' => $index % 2 === 0 ? 'male' : 'female', 'weight' => $species === 'cat' ? 4.2 : 6 + $index % 25,
            'public_id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
