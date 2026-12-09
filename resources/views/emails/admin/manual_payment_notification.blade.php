<!DOCTYPE html>
<html lang="fr">

<head>
    <meta charset="UTF-8">
    <title>Nouveau paiement Mobile Money déclaré</title>
</head>

<body style="margin:0; padding:0; background-color:#f4f4f4; font-family:Segoe UI, sans-serif;">
    @php
        $meta = $transaction->metadata ?? [];
        $custom = $meta['custom_fields'] ?? [];
        $payerPhone = $summary['payer_phone'] ?? ($meta['payer_phone'] ?? $transaction->numero ?? '-');
        $proofUrl = $summary['payment_proof_url'] ?? ($meta['payment_proof_url'] ?? null);
        $planName = $summary['plan_name'] ?? ($meta['plan_name'] ?? null);
        $stepLabels = [
            'registration' => 'Inscription initiale (Formule étudiante)',
            'installment' => 'Mensualité étudiante',
            'monthly' => 'Renouvellement mensuel',
            'full' => 'Paiement complet',
        ];
    @endphp

    <table width="100%" cellpadding="0" cellspacing="0" style="padding: 30px 0;">
        <tr>
            <td align="center">
                <table width="620" cellpadding="0" cellspacing="0"
                    style="background:#ffffff; border-radius:12px; padding:30px; border-top: 5px solid #162556;">

                    <tr>
                        <td align="center" style="padding-bottom:16px;">
                            <img src="https://backoffice.torahdiffusion.ci/static/media/logo.2de02bb2e7c86204209a.png"
                                width="110" alt="TDI">
                        </td>
                    </tr>

                    <tr>
                        <td style="text-align:center; padding-bottom:15px;">
                            <span style="display:inline-block; background:#fff7e0; color:#8a5a00; border:1px solid #f0b100; padding:5px 14px; border-radius:20px; font-size:13px; font-weight:bold;">
                                ⏳ PAIEMENT MOBILE MONEY À VÉRIFIER
                            </span>
                            <h2 style="color:#162556; margin:12px 0 4px 0;">{{ $typeLabel }}</h2>
                            <p style="color:#555; margin:0; font-size:15px;">
                                Un utilisateur vient de confirmer avoir effectué un transfert Mobile Money.
                            </p>
                        </td>
                    </tr>

                    <!-- SYNTHÈSE PAIEMENT -->
                    <tr>
                        <td style="padding:15px 0;">
                            <table width="100%" cellpadding="10" cellspacing="0"
                                style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; font-size:14px;">
                                <tr>
                                    <td style="color:#64748b; width:42%;"><strong>Montant déclaré :</strong></td>
                                    <td style="color:#162556; font-size:18px; font-weight:bold;">{{ $formattedAmount }} FCFA</td>
                                </tr>
                                <tr>
                                    <td style="color:#64748b;"><strong>Opérateur Mobile Money :</strong></td>
                                    <td style="font-weight:bold; color:#0f172a;">{{ $operatorLabel }}</td>
                                </tr>
                                <tr>
                                    <td style="color:#64748b;"><strong>Numéro émetteur :</strong></td>
                                    <td style="font-family:Consolas, monospace; font-weight:bold;">{{ $payerPhone }}</td>
                                </tr>
                                <tr>
                                    <td style="color:#64748b;"><strong>Capture du dépôt :</strong></td>
                                    <td>
                                        @if(!empty($proofUrl))
                                            <a href="{{ $proofUrl }}" style="color:#162556; font-weight:bold;">Voir la capture</a>
                                            <span style="color:#64748b; font-size:12px;">(également jointe à cet email)</span>
                                        @else
                                            <span style="color:#b91c1c;">Non fournie</span>
                                        @endif
                                    </td>
                                </tr>
                                <tr>
                                    <td style="color:#64748b;"><strong>Référence TDI :</strong></td>
                                    <td style="font-family:Consolas, monospace;">{{ $transaction->reference }}</td>
                                </tr>
                                <tr>
                                    <td style="color:#64748b;"><strong>Date :</strong></td>
                                    <td>{{ optional($transaction->created_at)->format('d/m/Y à H:i') }}</td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <!-- APERÇU CAPTURE -->
                    @if(!empty($proofUrl))
                        <tr>
                            <td align="center" style="padding:5px 0 15px 0;">
                                <a href="{{ $proofUrl }}">
                                    <img src="{{ $proofUrl }}" alt="Capture du dépôt Mobile Money"
                                        style="max-width:280px; max-height:420px; border:1px solid #e2e8f0; border-radius:8px;">
                                </a>
                            </td>
                        </tr>
                    @endif

                    <!-- COORDONNÉES CLIENT -->
                    <tr>
                        <td style="padding:10px 0;">
                            <h3 style="color:#162556; font-size:16px; margin:0 0 8px 0; border-bottom:1px solid #e2e8f0; padding-bottom:6px;">
                                👤 Coordonnées
                            </h3>
                            <p style="margin:4px 0; font-size:14px; color:#333;">
                                <strong>Nom :</strong> {{ $transaction->nom ?: 'Anonyme' }}<br>
                                <strong>Email :</strong> {{ $transaction->email ?: '-' }}<br>
                                <strong>Téléphone contact :</strong> {{ $transaction->numero ?: '-' }}
                                @if(!empty($meta['commune']))
                                    <br><strong>Commune :</strong> {{ $meta['commune'] }}
                                @endif
                            </p>
                        </td>
                    </tr>

                    <!-- DÉTAIL SELON TYPE -->
                    @if($transaction->type === 'cart' && !empty($custom['cart_details']))
                        <tr>
                            <td style="padding:10px 0;">
                                <h3 style="color:#162556; font-size:16px; margin:0 0 8px 0; border-bottom:1px solid #e2e8f0; padding-bottom:6px;">
                                    🛒 Détail de la commande (Boutique / Bibliothèque)
                                </h3>
                                <table width="100%" cellpadding="8" cellspacing="0" style="border-collapse:collapse; font-size:14px;">
                                    <thead>
                                        <tr style="background:#f0f4ff;">
                                            <th align="left">Article</th>
                                            <th align="center">Nature</th>
                                            <th align="center">Qté</th>
                                            <th align="right">Sous-total</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($custom['cart_details'] as $item)
                                            @php
                                                $fromSlug = strtolower(trim((string) ($item['itemFrom'] ?? '')));
                                                $isLibraryItem = $fromSlug !== 'boutique'
                                                    && (in_array($fromSlug, ['bibliotheque', 'bibliothèque'], true) || !empty($item['has_digital_link']));
                                            @endphp
                                            <tr style="border-bottom:1px solid #eee;">
                                                <td>{{ $item['title'] ?? 'Article' }}</td>
                                                <td align="center">
                                                    @if($isLibraryItem)
                                                        <span style="background:#dbeafe; color:#1e40af; padding:2px 8px; border-radius:10px; font-size:12px;">
                                                            📚 Bibliothèque (mail à déclencher)
                                                        </span>
                                                    @else
                                                        <span style="background:#f1f5f9; color:#334155; padding:2px 8px; border-radius:10px; font-size:12px;">
                                                            🛍️ Boutique
                                                        </span>
                                                    @endif
                                                </td>
                                                <td align="center">{{ $item['quantity'] ?? 1 }}</td>
                                                <td align="right">
                                                    {{ number_format(((float) ($item['price'] ?? 0)) * ((int) ($item['quantity'] ?? 1)), 0, ',', ' ') }} FCFA
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </td>
                        </tr>
                    @endif

                    @if($transaction->type === 'tsedaka')
                        <tr>
                            <td style="padding:10px 0;">
                                <h3 style="color:#162556; font-size:16px; margin:0 0 8px 0; border-bottom:1px solid #e2e8f0; padding-bottom:6px;">
                                    🤲 Détails du don (Tsedaka)
                                </h3>
                                <p style="margin:4px 0; font-size:14px; color:#333;">
                                    <strong>Don anonyme :</strong> {{ !empty($custom['anonymous']) ? 'Oui' : 'Non' }}<br>
                                    @if(!empty($custom['message']))
                                        <strong>Message du donateur :</strong><br>
                                        <em style="color:#475569;">« {{ $custom['message'] }} »</em>
                                    @endif
                                </p>
                            </td>
                        </tr>
                    @endif

                    @if($transaction->type === 'prayer-request')
                        <tr>
                            <td style="padding:10px 0;">
                                <h3 style="color:#162556; font-size:16px; margin:0 0 8px 0; border-bottom:1px solid #e2e8f0; padding-bottom:6px;">
                                    🙏 Détails de la demande de prière
                                </h3>
                                <p style="margin:4px 0; font-size:14px; color:#333;">
                                    <strong>Objet :</strong> {{ $custom['objet'] ?? '-' }}<br>
                                    @if(!empty($custom['montant_tsedaka']) && (float) $custom['montant_tsedaka'] > 0)
                                        <strong>Tsedaka additionnelle incluse :</strong> {{ number_format((float) $custom['montant_tsedaka'], 0, ',', ' ') }} FCFA<br>
                                    @endif
                                    <strong>Message :</strong><br>
                                    <span style="color:#475569;">{{ $custom['message'] ?? '-' }}</span>
                                </p>
                            </td>
                        </tr>
                    @endif

                    @if($transaction->type === 'subscription')
                        <tr>
                            <td style="padding:10px 0;">
                                <h3 style="color:#162556; font-size:16px; margin:0 0 8px 0; border-bottom:1px solid #e2e8f0; padding-bottom:6px;">
                                    🎓 Détails de l'abonnement Adhérent
                                </h3>
                                <p style="margin:4px 0; font-size:14px; color:#333;">
                                    @if(!empty($planName))
                                        <strong>Formule :</strong> {{ $planName }}<br>
                                    @endif
                                    <strong>Échéance :</strong> {{ $stepLabels[$transaction->payment_step ?? 'full'] ?? ($transaction->payment_step ?? 'Abonnement') }}
                                </p>
                            </td>
                        </tr>
                    @endif

                    <!-- BOUTON BACKOFFICE -->
                    <tr>
                        <td align="center" style="padding:25px 0 15px 0;">
                            <a href="{{ $backofficeUrl }}"
                                style="display:inline-block; padding:12px 24px; background:#162556; color:#ffffff; text-decoration:none; border-radius:8px; font-weight:bold; font-size:15px;">
                                Ouvrir le Back-Office pour valider & envoyer l'email
                            </a>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding-top:18px; text-align:center; font-size:12px; color:#94a3b8;">
                            Notification interne automatique — {{ config('app.name') }}
                        </td>
                    </tr>

                </table>
            </td>
        </tr>
    </table>
</body>

</html>
