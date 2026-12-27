<?php

namespace App\Services\Demo;

/**
 * Marcas e dados fixos do histórico de demonstração. As marcas (domínio de e-mail, SKU, nota) são
 * o que permite remover tudo depois sem tocar no que já existia.
 */
final class ClinicDemoHistory
{
    /** `.test` é reservado: nenhuma mensagem a estes endereços chega a alguém. */
    public const EMAIL_DOMAIN = 'demo-historico.test';

    public const SKU_PREFIX = 'DEMO-HIST-';

    public const NOTE = 'Histórico de demonstração (dado fictício)';

    /** Atendimentos por mês, do mais antigo ao atual. */
    public const MONTHLY_APPOINTMENTS = [92, 96, 104, 110, 118, 121, 133, 142, 150, 158, 171, 196, 214];

    public const CLIENTS = 170;

    /** nome => [peso, crescimento do peso nos últimos 30 dias] */
    public const SERVICE_WEIGHTS = [
        'Consulta clínica geral' => [34, 1.0],
        'Consulta para gatos' => [12, 1.0],
        'Vacina V10' => [16, 1.6],
        'Vacina antirrábica' => [11, 1.3],
        'Ultrassom abdominal' => [7, 1.0],
        'Hemograma e bioquímico' => [10, 1.0],
        'Castração' => [3, 1.0],
        'Limpeza de tártaro' => [3, 1.0],
        'Atendimento de emergência' => [4, 1.0],
    ];

    /** hora => peso: manhã cheia e pico no meio da tarde. */
    public const HOUR_WEIGHTS = [8 => 5, 9 => 9, 10 => 11, 11 => 8, 12 => 3, 13 => 5, 14 => 14, 15 => 17, 16 => 15, 17 => 8, 18 => 5];

    /** [nome, preço, custo, estoque final, mínimo] */
    public const PRODUCTS = [
        ['Ração premium cães adultos 10 kg', 189.90, 128.00, 14, 6],
        ['Ração gatos castrados 3 kg', 98.50, 63.00, 3, 8],
        ['Antipulgas comprimido', 74.90, 45.50, 22, 10],
        ['Vermífugo cães até 10 kg', 32.90, 17.80, 4, 12],
        ['Shampoo hipoalergênico 500 ml', 46.90, 24.00, 9, 5],
        ['Colar elizabetano M', 28.00, 12.50, 2, 5],
    ];

    /** [descrição, valor mensal, dia do vencimento] */
    public const MONTHLY_EXPENSES = [
        ['Aluguel da clínica', 6500.00, 5],
        ['Folha de pagamento', 14800.00, 6],
        ['Energia elétrica', 1240.00, 12],
    ];

    public const FIRST_NAMES = ['Ana', 'Bruno', 'Camila', 'Diego', 'Elaine', 'Fábio', 'Gabriela', 'Henrique', 'Isabela', 'Jorge', 'Karina', 'Leandro', 'Mariana', 'Nelson', 'Olívia', 'Paulo', 'Renata', 'Sérgio', 'Tatiana', 'Vinícius'];

    public const LAST_NAMES = ['Almeida', 'Barbosa', 'Cardoso', 'Duarte', 'Esteves', 'Ferreira', 'Gomes', 'Lima', 'Moraes'];

    public const PETS = [['Thor', 'dog', 'Labrador'], ['Mel', 'dog', 'Shih Tzu'], ['Luna', 'cat', 'Siamês'], ['Bob', 'dog', 'Sem raça definida'], ['Nina', 'dog', 'Poodle'], ['Simba', 'cat', 'Persa'], ['Fred', 'dog', 'Beagle'], ['Amora', 'dog', 'Golden Retriever'], ['Mingau', 'cat', 'Sem raça definida'], ['Pipoca', 'dog', 'Yorkshire']];
}
