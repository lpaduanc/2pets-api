{{--
    Fatura de atendimento em PDF (dompdf). Tudo tabela e bloco: dompdf não suporta flexbox nem grid.
    `notes` não entra: guarda também anotação interna do profissional.
--}}
@php
    $money = fn ($value) => 'R$ '.number_format((float) $value, 2, ',', '.');
    $qty = fn ($value) => rtrim(rtrim(number_format((float) $value, 3, ',', '.'), '0'), ',');
    $pet = $invoice->appointment?->pet;
@endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>Fatura {{ $invoice->invoice_number }}</title>
    <style>
        @page { margin: 22mm 18mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1f2933; }
        h1 { font-size: 16px; margin: 0 0 2px; }
        h2 { font-size: 13px; margin: 18px 0 6px; border-bottom: 1px solid #d8dee9; padding-bottom: 3px; }
        .header { border-bottom: 2px solid #5D87FF; padding-bottom: 8px; margin-bottom: 14px; }
        .header td { vertical-align: top; }
        .issuer { font-size: 14px; font-weight: bold; }
        .muted { color: #6b7684; font-size: 10px; }
        .right { text-align: right; }
        table { width: 100%; border-collapse: collapse; }
        .data td { padding: 2px 0; vertical-align: top; }
        .data td.label { width: 130px; color: #6b7684; }
        .items th, .items td { border: 1px solid #d8dee9; padding: 6px; text-align: left; vertical-align: top; }
        .items th { background: #f2f5fb; font-size: 10px; text-transform: uppercase; }
        .items td.num, .items th.num { text-align: right; white-space: nowrap; }
        .totals { width: 45%; margin-left: 55%; margin-top: 8px; }
        .totals td { padding: 3px 0; }
        .totals .grand td { font-size: 14px; font-weight: bold; border-top: 1px solid #1f2933; padding-top: 6px; }
        .status { border: 1px solid #d8dee9; background: #f2f5fb; padding: 6px; margin-bottom: 12px; font-weight: bold; }
        .notice { margin-top: 24px; }
    </style>
</head>
<body>
<table class="header">
    <tr>
        <td>
            <div class="issuer">{{ $issuer['name'] }}</div>
            @if ($issuer['document'])<div class="muted">{{ $issuer['document'] }}</div>@endif
            @if ($issuer['address'] || $issuer['city'])
                <div class="muted">{{ $issuer['address'] }}{{ $issuer['address'] && $issuer['city'] ? ' — ' : '' }}{{ $issuer['city'] }}{{ $issuer['state'] ? '/'.$issuer['state'] : '' }}</div>
            @endif
            @if ($issuer['phone'])<div class="muted">Tel. {{ $issuer['phone'] }}</div>@endif
        </td>
        <td class="right">
            <h1>Fatura {{ $invoice->invoice_number }}</h1>
            <div class="muted">Emitida em {{ $invoice->issue_date?->format('d/m/Y') ?? '—' }}</div>
            <div class="muted">Vencimento {{ $invoice->due_date?->format('d/m/Y') ?? '—' }}</div>
        </td>
    </tr>
</table>

<div class="status">Situação: {{ $statusLabel }}</div>

<h2>Cliente</h2>
<table class="data">
    <tr><td class="label">Nome</td><td>{{ $invoice->client?->name ?? '—' }}</td></tr>
    @if ($pet)<tr><td class="label">Animal</td><td>{{ $pet->name }}</td></tr>@endif
</table>

<h2>Itens</h2>
<table class="items">
    <thead>
    <tr>
        <th>Descrição</th>
        <th class="num">Qtd.</th>
        <th class="num">Valor unit.</th>
        <th class="num">Total</th>
    </tr>
    </thead>
    <tbody>
    @forelse ($items as $item)
        <tr>
            <td>{{ $item['description'] }}</td>
            <td class="num">{{ $qty($item['quantity']) }}</td>
            <td class="num">{{ $money($item['unit_price']) }}</td>
            <td class="num">{{ $money($item['total']) }}</td>
        </tr>
    @empty
        <tr><td colspan="4">Nenhum item nesta fatura.</td></tr>
    @endforelse
    </tbody>
</table>

<table class="totals">
    <tr><td>Subtotal</td><td class="right">{{ $money($invoice->subtotal) }}</td></tr>
    @if ((float) $invoice->discount > 0)
        <tr><td>Desconto</td><td class="right">− {{ $money($invoice->discount) }}</td></tr>
    @endif
    @if ((float) $invoice->tax > 0)
        <tr><td>Taxas</td><td class="right">{{ $money($invoice->tax) }}</td></tr>
    @endif
    <tr class="grand"><td>Total</td><td class="right">{{ $money($invoice->total) }}</td></tr>
    @if ($invoice->isPending() && $invoice->amountPaid() > 0)
        <tr><td>Já pago</td><td class="right">{{ $money($invoice->amountPaid()) }}</td></tr>
        <tr><td>Falta pagar</td><td class="right">{{ $money($invoice->balanceDue()) }}</td></tr>
    @endif
</table>

@if ($invoice->isPaid())
    <h2>Pagamento</h2>
    <table class="data">
        <tr><td class="label">Data</td><td>{{ $invoice->payment_date?->format('d/m/Y') ?? '—' }}</td></tr>
        @if ($paymentMethodLabel)<tr><td class="label">Forma</td><td>{{ $paymentMethodLabel }}</td></tr>@endif
    </table>
@endif

<p class="muted notice">Este documento não substitui a nota fiscal.</p>
</body>
</html>
