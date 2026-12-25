<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Invoice {{ $record->invoice_number }}</title>
    <style>
        body { max-width: 45rem; margin: 2rem auto; padding: 0 1rem; font: 1rem/1.5 system-ui, sans-serif; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: .5rem; border-bottom: 1px solid #aaa; text-align: start; }
        td:last-child, th:last-child { text-align: end; }
        dt { font-weight: bold; }
        dd { margin: 0 0 .5rem; }
    </style>
</head>
<body>
<main>
    <h1>Invoice {{ $record->invoice_number }}</h1>
    <dl>
        <dt>Billed company</dt>
        <dd>{{ $company->legal_name ?: $company->name }}</dd>
        <dt>Issue date</dt>
        <dd>{{ $record->issue_date->toDateString() }}</dd>
        <dt>Due date</dt>
        <dd>{{ $record->due_date->toDateString() }}</dd>
        <dt>Subscription period</dt>
        <dd>{{ $periodStart && $periodEnd ? $periodStart.' to '.$periodEnd : 'Not recorded' }}</dd>
        <dt>Status</dt>
        <dd>{{ ucfirst($record->status) }}</dd>
    </dl>
    <table>
        <thead><tr><th scope="col">Charge</th><th scope="col">Amount</th></tr></thead>
        <tbody>
        <tr><th scope="row">Subtotal</th><td>{{ $record->currency }} {{ $record->subtotal }}</td></tr>
        <tr><th scope="row">Tax</th><td>{{ $record->currency }} {{ $record->tax_amount }}</td></tr>
        </tbody>
        <tfoot>
        <tr><th scope="row">Total</th><td>{{ $record->currency }} {{ $record->total_amount }}</td></tr>
        </tfoot>
    </table>
</main>
</body>
</html>
