@php
    $meta = $transaction->metadata ?? [];
    $custom = $meta['custom_fields'] ?? [];
    $payerPhone = $summary['payer_phone'] ?? ($meta['payer_phone'] ?? $transaction->numero ?? '-');
    $operatorRef = $summary['operator_reference'] ?? ($meta['operator_reference'] ?? null);
@endphp
NOUVEAU PAIEMENT MOBILE MONEY À VÉRIFIER — {{ $typeLabel }}

Montant déclaré : {{ $formattedAmount }} FCFA
Opérateur Mobile Money : {{ $operatorLabel }}
Numéro émetteur : {{ $payerPhone }}
@if(!empty($operatorRef))
Référence SMS : {{ $operatorRef }}
@endif
Référence TDI : {{ $transaction->reference }}

Client : {{ $transaction->nom ?: 'Anonyme' }}
Email : {{ $transaction->email ?: '-' }}
Téléphone : {{ $transaction->numero ?: '-' }}

Rendez-vous dans le Back-Office pour vérifier la réception Mobile Money et déclencher l'envoi de l'email client :
{{ $backofficeUrl }}
