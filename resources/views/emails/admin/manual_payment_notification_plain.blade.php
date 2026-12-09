@php
    $meta = $transaction->metadata ?? [];
    $payerPhone = $summary['payer_phone'] ?? ($meta['payer_phone'] ?? $transaction->numero ?? '-');
    $proofUrl = $summary['payment_proof_url'] ?? ($meta['payment_proof_url'] ?? null);
@endphp
NOUVEAU PAIEMENT MOBILE MONEY À VÉRIFIER — {{ $typeLabel }}

Montant déclaré : {{ $formattedAmount }} FCFA
Opérateur Mobile Money : {{ $operatorLabel }}
Numéro émetteur : {{ $payerPhone }}
Capture du dépôt : {{ $proofUrl ?: 'Non fournie' }} (jointe à cet email)
Référence TDI : {{ $transaction->reference }}

Client : {{ $transaction->nom ?: 'Anonyme' }}
Email : {{ $transaction->email ?: '-' }}
Téléphone : {{ $transaction->numero ?: '-' }}

Rendez-vous dans le Back-Office pour vérifier la réception Mobile Money et déclencher l'envoi de l'email client :
{{ $backofficeUrl }}
