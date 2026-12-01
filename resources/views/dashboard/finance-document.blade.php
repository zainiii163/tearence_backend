<!doctype html><html lang="en"><head><meta charset="utf-8"><title>{{ $receipt ? 'Receipt' : 'Invoice' }} {{ $document['number'] }}</title><style>body{font:16px sans-serif;max-width:850px;margin:50px auto;padding:24px;color:#172e3a}table{border-collapse:collapse;width:100%;margin:30px 0}td,th{padding:12px;text-align:left;border-bottom:1px solid #ddd}button{padding:12px}@media print{button{display:none}}</style></head><body>
<button onclick="window.print()">Print / Save as PDF</button>
<h1>{{ $receipt ? 'Receipt' : 'Invoice' }}</h1><p>{{ $document['number'] }}</p>
<h2>{{ $document['issuer_name'] }}</h2><p>To: {{ $document['recipient_name'] }}<br>{{ $document['recipient_email'] ?? '' }}</p>
<p>Issued: {{ $document['created_at'] }}<br>@if($document['due_date'])Due: {{ $document['due_date'] }}@endif</p>
<table><thead><tr><th>Description</th><th>Quantity</th><th>Unit price</th><th>Total</th></tr></thead><tbody>@foreach($document['items'] as $item)<tr><td>{{ $item['description'] }}</td><td>{{ $item['quantity'] }}</td><td>{{ number_format($item['unit_price'], 2) }}</td><td>{{ number_format($item['quantity'] * $item['unit_price'], 2) }}</td></tr>@endforeach</tbody></table>
<h2>Total: {{ $document['currency'] }} {{ number_format($document['total'], 2) }}</h2>
<p>Status: {{ $document['status'] }} @if($document['paid_at']) · Paid / recorded: {{ $document['paid_at'] }} @endif</p>
@if(!empty($document['reference']))<p>Payment reference: {{ $document['reference'] }}</p>@endif
<p>{{ $document['notes'] ?? '' }}</p></body></html>
