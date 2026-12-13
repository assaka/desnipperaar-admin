@extends('layouts.app')
@section('title', $bon->bon_number)

@php
    // Render the whole bon page in the order's language (the customer signs here).
    $locale = in_array($bon->order->locale, ['nl', 'en', 'fr', 'es'], true) ? $bon->order->locale : 'nl';

    $svc = [
        'nl' => ['ophaal' => 'Ophaalservice', 'breng' => 'Brengservice', 'bezorging' => 'Bezorging container', 'retour' => 'Container retour'],
        'en' => ['ophaal' => 'Pickup service', 'breng' => 'Drop-off service', 'bezorging' => 'Container delivery', 'retour' => 'Container return'],
        'fr' => ['ophaal' => 'Service d\'enlèvement', 'breng' => 'Service de dépôt', 'bezorging' => 'Livraison conteneur', 'retour' => 'Retour conteneur'],
        'es' => ['ophaal' => 'Servicio de recogida', 'breng' => 'Servicio de entrega', 'bezorging' => 'Entrega contenedor', 'retour' => 'Retorno contenedor'],
    ][$locale];

    // Een abonnementsrit is geen losse klus met een prijs. Bezorging en retour
    // nemen bovendien niets mee, dus daar hoort geen "werkelijk opgehaald" bij.
    $isSubVisit  = $bon->order->isAbonnement();
    $isCollecting = ! in_array($bon->mode, ['bezorging', 'retour'], true);

    $win = [
        'nl' => ['ochtend' => 'Ochtend', 'middag' => 'Middag', 'avond' => 'Avond'],
        'en' => ['ochtend' => 'Morning', 'middag' => 'Afternoon', 'avond' => 'Evening'],
        'fr' => ['ochtend' => 'Matin', 'middag' => 'Après-midi', 'avond' => 'Soir'],
        'es' => ['ochtend' => 'Mañana', 'middag' => 'Tarde', 'avond' => 'Noche'],
    ][$locale];

    // Line-item labels keyed by the Dutch source label produced by Pricing::quote().
    $lineLabels = [
        'Eerste doos'                => ['nl' => 'Eerste doos', 'en' => 'First box', 'fr' => 'Première boîte', 'es' => 'Primera caja'],
        'Volgende dozen'             => ['nl' => 'Volgende dozen', 'en' => 'Additional boxes', 'fr' => 'Boîtes suivantes', 'es' => 'Cajas adicionales'],
        'Kennismaking — eerste doos' => ['nl' => 'Kennismaking · eerste doos', 'en' => 'Introductory · first box', 'fr' => 'Découverte · première boîte', 'es' => 'Bienvenida · primera caja'],
        'Daarna eerste doos'         => ['nl' => 'Daarna eerste doos', 'en' => 'Then first box', 'fr' => 'Puis première boîte', 'es' => 'Luego primera caja'],
        'Eerste rolcontainer 240 L'  => ['nl' => 'Eerste rolcontainer 240 L', 'en' => 'First roll container 240 L', 'fr' => 'Premier conteneur roulant 240 L', 'es' => 'Primer contenedor con ruedas 240 L'],
        'Volgende rolcontainers'     => ['nl' => 'Volgende rolcontainers', 'en' => 'Additional roll containers', 'fr' => 'Conteneurs roulants suivants', 'es' => 'Contenedores con ruedas adicionales'],
        'Extra rit, container blijft staan' => ['nl' => 'Extra rit, container blijft staan', 'en' => 'Extra trip, container stays', 'fr' => 'Trajet supplémentaire, le conteneur reste', 'es' => 'Viaje adicional, el contenedor se queda'],
        'Huur rolcontainer 240 L, eerste maand' => ['nl' => 'Huur rolcontainer 240 L, eerste maand', 'en' => 'Roll container 240 L rental, first month', 'fr' => 'Location conteneur roulant 240 L, premier mois', 'es' => 'Alquiler contenedor con ruedas 240 L, primer mes'],
        'Huur rolcontainer 240 L per maand' => ['nl' => 'Huur rolcontainer 240 L per maand', 'en' => 'Roll container 240 L rental per month', 'fr' => 'Location conteneur roulant 240 L par mois', 'es' => 'Alquiler contenedor con ruedas 240 L al mes'],
        'HDD'                        => ['nl' => 'HDD', 'en' => 'HDD', 'fr' => 'HDD', 'es' => 'HDD'],
        'SSD / NVMe'                 => ['nl' => 'SSD / NVMe', 'en' => 'SSD / NVMe', 'fr' => 'SSD / NVMe', 'es' => 'SSD / NVMe'],
        'USB / SD'                   => ['nl' => 'USB / SD', 'en' => 'USB / SD', 'fr' => 'USB / SD', 'es' => 'USB / SD'],
        'Telefoon / tablet'          => ['nl' => 'Telefoon / tablet', 'en' => 'Phone / tablet', 'fr' => 'Téléphone / tablette', 'es' => 'Teléfono / tableta'],
        'Laptop'                     => ['nl' => 'Laptop', 'en' => 'Laptop', 'fr' => 'Laptop', 'es' => 'Laptop'],
        'Printer / kopieerapparaat'  => ['nl' => 'Printer / kopieerapparaat', 'en' => 'Printer / copier', 'fr' => 'Imprimante / copieur', 'es' => 'Impresora / fotocopiadora'],
        'Backup-tape (LTO)'          => ['nl' => 'Backup-tape (LTO)', 'en' => 'Backup tape (LTO)', 'fr' => 'Bande de sauvegarde (LTO)', 'es' => 'Cinta de copia (LTO)'],
    ];
    $ll = fn ($label) => $lineLabels[$label][$locale] ?? $label;

    $T = [
        'nl' => [
            'signed' => 'getekend', 'not_signed' => 'nog niet getekend', 'order_link' => '← order',
            'customer' => 'Klant', 'pickup_moment' => 'Ophaalmoment', 'flexible' => 'flexibel',
            'pickup_address' => 'Ophaaladres', 'invoice_address' => 'Factuuradres',
            'locked_pre' => 'Bon is bevestigd &amp; getekend op', 'locked_post' => 'Alle velden zijn vergrendeld voor audit-integriteit.',
            'view_pdf' => 'Bekijk PDF', 'driver' => 'Chauffeur', 'no_driver' => 'Nog geen chauffeur',
            'actual_collected' => 'Werkelijk opgehaald',
            'diff_warning' => 'Werkelijk opgehaald wijkt af van bestelling. Deze aantallen staan op de factuur.',
            'adjust_hint' => 'Pas aan als de klant meer of minder aanbood dan besteld. Besteld is voorgevuld.',
            'boxes' => 'Dozen', 'roll_containers' => 'Rolcontainers', 'ordered' => 'besteld',
            'overview' => 'Overzicht', 'original' => 'Origineel', 'based_on_order' => 'op basis van bestelling',
            'corrected' => 'Gecorrigeerd', 'based_on_actual' => 'op basis van werkelijk opgehaald (dit wordt gefactureerd)',
            'subtotal' => 'Subtotaal', 'subtotal_excl' => 'Subtotaal excl. korting',
            'discount_intro' => 'Korting kennismaking', 'discount_pilot' => 'Korting Amsterdam-pilot',
            'coupon' => 'Kortingscode', 'vat' => 'BTW 21%', 'total_incl' => 'Totaal incl. BTW', 'difference' => 'Verschil',
            'seal_numbers' => 'Zegelnummers', 'seal_hint' => 'Eén per regel of gescheiden door komma\'s.',
            'notes' => 'Notities', 'signatures' => 'Handtekeningen', 'signed_check' => '✓ Getekend',
            'sign_again' => 'Opnieuw tekenen', 'clear' => 'Wissen', 'tap_to_sign' => 'Tik hier om te tekenen', 'done' => 'Klaar', 'cancel' => 'Annuleren', 'not_assigned' => 'nog niet toegewezen',
            'sign_note' => 'Zodra de klant tekent wordt de ophaaldatum automatisch vastgelegd en gaat de getekende bon als PDF naar de klant. De chauffeur-handtekening wordt automatisch ingevuld vanuit het chauffeur-profiel.',
            'cannot_sign' => 'De klant kan niet ondertekenen',
            'waiver_reason' => 'Reden (verplicht)',
            'waiver_ph' => 'Bijvoorbeeld geen tekenbevoegde aanwezig. Noteer wie de dozen in ontvangst heeft genomen.',
            'waiver_badge' => 'Afgerond zonder ondertekening',
            'waiver_by' => 'vastgelegd door',
            'waiver_hint' => 'Zonder handtekening geldt deze reden als aftekening. De bon wordt daarna verstuurd en gefactureerd zoals gebruikelijk.',
            'confirm_email' => 'Bevestig & mailen', 'more_than' => ' meer dan besteld.', 'less_than' => ' minder dan besteld.',
        ],
        'en' => [
            'signed' => 'signed', 'not_signed' => 'not signed yet', 'order_link' => '← order',
            'customer' => 'Customer', 'pickup_moment' => 'Pickup', 'flexible' => 'flexible',
            'pickup_address' => 'Pickup address', 'invoice_address' => 'Invoice address',
            'locked_pre' => 'Bon confirmed &amp; signed on', 'locked_post' => 'All fields are locked for audit integrity.',
            'view_pdf' => 'View PDF', 'driver' => 'Driver', 'no_driver' => 'No driver yet',
            'actual_collected' => 'Actually collected',
            'diff_warning' => 'Actually collected differs from the order. These amounts go on the invoice.',
            'adjust_hint' => 'Adjust if the customer offered more or less than ordered. Ordered is pre-filled.',
            'boxes' => 'Boxes', 'roll_containers' => 'Roll containers', 'ordered' => 'ordered',
            'overview' => 'Overview', 'original' => 'Original', 'based_on_order' => 'based on the order',
            'corrected' => 'Corrected', 'based_on_actual' => 'based on what was actually collected (this is invoiced)',
            'subtotal' => 'Subtotal', 'subtotal_excl' => 'Subtotal excl. discount',
            'discount_intro' => 'Introductory discount', 'discount_pilot' => 'Amsterdam pilot discount',
            'coupon' => 'Discount code', 'vat' => 'VAT 21%', 'total_incl' => 'Total incl. VAT', 'difference' => 'Difference',
            'seal_numbers' => 'Seal numbers', 'seal_hint' => 'One per line or separated by commas.',
            'notes' => 'Notes', 'signatures' => 'Signatures', 'signed_check' => '✓ Signed',
            'sign_again' => 'Sign again', 'clear' => 'Clear', 'tap_to_sign' => 'Tap here to sign', 'done' => 'Done', 'cancel' => 'Cancel', 'not_assigned' => 'not yet assigned',
            'sign_note' => 'Once the customer signs, the pickup date is recorded automatically and the signed bon is sent as a PDF to the customer. The driver signature is filled in automatically from the driver profile.',
            'cannot_sign' => 'The customer is unable to sign',
            'waiver_reason' => 'Reason (required)',
            'waiver_ph' => 'For example no authorised signatory present. Note who took receipt of the boxes.',
            'waiver_badge' => 'Completed without a signature',
            'waiver_by' => 'recorded by',
            'waiver_hint' => 'Without a signature this reason serves as sign-off. The bon is then sent and invoiced as usual.',
            'confirm_email' => 'Confirm & email', 'more_than' => ' more than ordered.', 'less_than' => ' less than ordered.',
        ],
        'fr' => [
            'signed' => 'signé', 'not_signed' => 'pas encore signé', 'order_link' => '← commande',
            'customer' => 'Client', 'pickup_moment' => 'Enlèvement', 'flexible' => 'flexible',
            'pickup_address' => "Adresse d'enlèvement", 'invoice_address' => 'Adresse de facturation',
            'locked_pre' => 'Bon confirmé &amp; signé le', 'locked_post' => 'Tous les champs sont verrouillés pour l\'intégrité de l\'audit.',
            'view_pdf' => 'Voir le PDF', 'driver' => 'Chauffeur', 'no_driver' => 'Pas encore de chauffeur',
            'actual_collected' => 'Réellement collecté',
            'diff_warning' => 'Le réellement collecté diffère de la commande. Ces quantités figurent sur la facture.',
            'adjust_hint' => 'Ajustez si le client a proposé plus ou moins que commandé. La commande est pré-remplie.',
            'boxes' => 'Boîtes', 'roll_containers' => 'Conteneurs roulants', 'ordered' => 'commandé',
            'overview' => 'Aperçu', 'original' => 'Original', 'based_on_order' => 'd\'après la commande',
            'corrected' => 'Corrigé', 'based_on_actual' => 'd\'après le réellement collecté (c\'est ce qui est facturé)',
            'subtotal' => 'Sous-total', 'subtotal_excl' => 'Sous-total hors remise',
            'discount_intro' => 'Remise découverte', 'discount_pilot' => 'Remise pilote Amsterdam',
            'coupon' => 'Code de réduction', 'vat' => 'TVA 21%', 'total_incl' => 'Total TTC', 'difference' => 'Différence',
            'seal_numbers' => 'Numéros de scellés', 'seal_hint' => 'Un par ligne ou séparés par des virgules.',
            'notes' => 'Notes', 'signatures' => 'Signatures', 'signed_check' => '✓ Signé',
            'sign_again' => 'Signer à nouveau', 'clear' => 'Effacer', 'tap_to_sign' => 'Touchez ici pour signer', 'done' => 'Terminé', 'cancel' => 'Annuler', 'not_assigned' => 'pas encore attribué',
            'sign_note' => 'Dès que le client signe, la date d\'enlèvement est enregistrée automatiquement et le bon signé est envoyé en PDF au client. La signature du chauffeur est renseignée automatiquement depuis le profil du chauffeur.',
            'cannot_sign' => "Le client n'est pas en mesure de signer",
            'waiver_reason' => 'Motif (obligatoire)',
            'waiver_ph' => 'Par exemple aucun signataire habilité sur place. Notez qui a pris réception des boîtes.',
            'waiver_badge' => 'Clôturé sans signature',
            'waiver_by' => 'enregistré par',
            'waiver_hint' => "Sans signature, ce motif tient lieu de validation. Le bon est ensuite envoyé et facturé comme à l'accoutumée.",
            'confirm_email' => 'Confirmer & envoyer', 'more_than' => ' de plus que commandé.', 'less_than' => ' de moins que commandé.',
        ],
        'es' => [
            'signed' => 'firmado', 'not_signed' => 'aún sin firmar', 'order_link' => '← pedido',
            'customer' => 'Cliente', 'pickup_moment' => 'Recogida', 'flexible' => 'flexible',
            'pickup_address' => 'Dirección de recogida', 'invoice_address' => 'Dirección de facturación',
            'locked_pre' => 'Bon confirmado &amp; firmado el', 'locked_post' => 'Todos los campos están bloqueados por integridad de auditoría.',
            'view_pdf' => 'Ver PDF', 'driver' => 'Conductor', 'no_driver' => 'Sin conductor aún',
            'actual_collected' => 'Realmente recogido',
            'diff_warning' => 'Lo realmente recogido difiere del pedido. Estas cantidades aparecen en la factura.',
            'adjust_hint' => 'Ajuste si el cliente ofreció más o menos de lo pedido. El pedido viene rellenado.',
            'boxes' => 'Cajas', 'roll_containers' => 'Contenedores con ruedas', 'ordered' => 'pedido',
            'overview' => 'Resumen', 'original' => 'Original', 'based_on_order' => 'según el pedido',
            'corrected' => 'Corregido', 'based_on_actual' => 'según lo realmente recogido (esto se factura)',
            'subtotal' => 'Subtotal', 'subtotal_excl' => 'Subtotal sin descuento',
            'discount_intro' => 'Descuento de bienvenida', 'discount_pilot' => 'Descuento piloto Ámsterdam',
            'coupon' => 'Código de descuento', 'vat' => 'IVA 21%', 'total_incl' => 'Total con IVA', 'difference' => 'Diferencia',
            'seal_numbers' => 'Números de precinto', 'seal_hint' => 'Uno por línea o separados por comas.',
            'notes' => 'Notas', 'signatures' => 'Firmas', 'signed_check' => '✓ Firmado',
            'sign_again' => 'Firmar de nuevo', 'clear' => 'Borrar', 'tap_to_sign' => 'Toque aquí para firmar', 'done' => 'Listo', 'cancel' => 'Cancelar', 'not_assigned' => 'aún sin asignar',
            'sign_note' => 'En cuanto el cliente firma, la fecha de recogida se registra automáticamente y el bon firmado se envía en PDF al cliente. La firma del conductor se rellena automáticamente desde el perfil del conductor.',
            'cannot_sign' => 'El cliente no está en condiciones de firmar',
            'waiver_reason' => 'Motivo (obligatorio)',
            'waiver_ph' => 'Por ejemplo ningún firmante autorizado presente. Anote quién recibió las cajas.',
            'waiver_badge' => 'Cerrado sin firma',
            'waiver_by' => 'registrado por',
            'waiver_hint' => 'Sin firma este motivo hace las veces de validación. El bon se envía y se factura como de costumbre.',
            'confirm_email' => 'Confirmar & enviar', 'more_than' => ' más de lo pedido.', 'less_than' => ' menos de lo pedido.',
        ],
    ][$locale];

    // Labels the Alpine live-quote rebuilds client-side.
    $jsL = [
        'eersteDoos'    => $ll('Eerste doos'),
        'volgendeDozen' => $ll('Volgende dozen'),
        'kennismaking'  => $ll('Kennismaking — eerste doos'),
        'daarnaEerste'  => $ll('Daarna eerste doos'),
        'eersteCont'    => $ll('Eerste rolcontainer 240 L'),
        'volgendeCont'  => $ll('Volgende rolcontainers'),
        'media'         => array_map($ll, \App\Support\Pricing::MEDIA_LABELS),
        'subtotaal'     => $T['subtotal'],
        'subtotaalExcl' => $T['subtotal_excl'],
        'meer'          => $T['more_than'],
        'minder'        => $T['less_than'],
    ];
@endphp

@section('content')
    <div class="flex justify-between items-baseline mb-4">
        <div>
            <h1 class="text-2xl font-black font-mono">{{ $bon->bon_number }}</h1>
            <div class="text-sm text-gray-600">
                {{ $svc[$bon->mode] ?? (ucfirst($bon->mode) . 'service') }} ·
                <a href="{{ route('orders.show', $bon->order) }}" class="underline">{{ $bon->order->order_number }}</a>
                @if ($bon->picked_up_at && $bon->handtekeningKwijtgescholden())
                    · <span class="bg-amber-600 text-white px-2 py-0.5 text-xs font-bold uppercase">{{ $T['waiver_badge'] }} {{ $bon->picked_up_at->format('Y-m-d H:i') }}</span>
                @elseif ($bon->picked_up_at)
                    · <span class="bg-green-700 text-white px-2 py-0.5 text-xs font-bold uppercase">{{ $T['signed'] }} {{ $bon->picked_up_at->format('Y-m-d H:i') }}</span>
                @else
                    · <span class="bg-gray-600 text-white px-2 py-0.5 text-xs font-bold uppercase">{{ $T['not_signed'] }}</span>
                @endif
            </div>
        </div>
        <a href="{{ route('orders.show', $bon->order) }}" class="text-sm underline">{{ $T['order_link'] }}</a>
    </div>

    @if (session('status'))
        <div class="bg-green-100 border border-green-400 text-green-700 px-3 py-2 mb-4 text-sm">{{ session('status') }}</div>
    @endif

    @if (session('warning'))
        <div class="bg-yellow-100 border border-yellow-400 text-yellow-800 px-3 py-2 mb-4 text-sm">{{ session('warning') }}</div>
    @endif

    <section class="flex gap-6 mb-6">
        <div class="w-1/2 min-w-0">
            <h2 class="font-black mb-2">{{ $T['customer'] }}</h2>
            <div>{{ $bon->order->customer_name }}</div>
            {{-- Waar de wagen heen gaat. Staat er een apart ophaaladres op de
                 order, dan hoort dat hier en gaat het klantadres eronder als
                 factuuradres, want de chauffeur staat straks op het eerste. --}}
            @php $ophaalAdres = $bon->order->pickupLocation(); @endphp
            <div class="text-sm">{{ $ophaalAdres['address'] }}<br>{{ $ophaalAdres['postcode'] }} {{ $ophaalAdres['city'] }}</div>
            @if ($bon->order->hasSeparatePickupAddress())
                <div class="text-xs text-gray-500 mt-1">{{ $T['pickup_address'] }}</div>
                <div class="text-xs text-gray-500 mt-2">{{ $T['invoice_address'] }}: {{ $bon->order->customer_address }}, {{ $bon->order->customer_postcode }} {{ $bon->order->customer_city }}</div>
            @endif
        </div>
        <div class="w-1/2 min-w-0">
            @php
                // Bij een abonnementsrit staat de datum op de bon, niet op de
                // order. En de kop hangt af van wat we komen doen.
                $momentDate = $isSubVisit ? $bon->planned_for : $bon->order->pickup_date;
                $momentWin  = $isSubVisit ? $bon->planned_window : $bon->order->pickup_window;
                $momentKop  = $bon->mode === 'bezorging' ? 'Bezorgmoment'
                            : ($bon->mode === 'retour' ? 'Retourmoment' : $T['pickup_moment']);
            @endphp
            <h2 class="font-black mb-2">{{ $momentKop }}</h2>
            @if ($momentDate)
                <div>{{ ucfirst($momentDate->locale($locale)->translatedFormat('l d F Y')) }}</div>
                <div class="text-sm">{{ $momentWin ? ($win[$momentWin] ?? ucfirst($momentWin)) : $T['flexible'] }}@switch($momentWin)@case('ochtend') · 08:00–12:00 @break @case('middag') · 12:00–17:00 @break @case('avond') · 17:00–20:00 @break @endswitch</div>
            @else
                <div class="text-sm text-gray-500">—</div>
            @endif
            <a href="{{ $publicPdfUrl }}" target="_blank" title="PDF" class="inline-block mt-3">
                <img src="{{ $qrDataUri }}" alt="QR — PDF" style="width:120px;height:120px;display:block;">
            </a>
        </div>
    </section>

    @php $locked = $bon->picked_up_at && $bon->isAfgetekend(); @endphp

    @if ($locked)
        <div class="bg-green-100 border border-green-600 text-green-900 px-3 py-3 mb-4 flex justify-between items-center">
            <div class="text-sm">
                <strong>{!! $T['locked_pre'] !!} {{ $bon->picked_up_at->format('d-m-Y H:i') }}.</strong>
                {{ $T['locked_post'] }}
            </div>
            <div class="flex gap-2 items-center">
                {{-- De bon gaat bij het tekenen één keer automatisch de deur uit.
                     Mislukt dat (geen verbinding), dan kan hij hier opnieuw. --}}
                <form method="POST" action="{{ route('bons.resend', $bon) }}"
                      onsubmit="return confirm('Getekende bon opnieuw sturen naar {{ $bon->order->customer_email }}?')">
                    @csrf
                    <button class="bg-gray-200 text-black px-3 py-2 text-xs uppercase font-bold whitespace-nowrap">Resend</button>
                </form>
                <a href="{{ route('bons.pdf', $bon) }}" target="_blank" class="bg-black text-yellow-400 px-3 py-2 text-xs uppercase font-bold no-underline">{{ $T['view_pdf'] }}</a>
            </div>
        </div>
    @endif

    @php
        $expMedia  = $bon->order->media_items ?? [];
        $actMedia  = !empty($bon->actual_media) ? $bon->actual_media : $expMedia;
        $mediaKeys = array_keys(\App\Support\Pricing::mediaTiers());
    @endphp

    <div x-data="{
        L: {{ \Illuminate\Support\Js::from($jsL) }},
        expBoxes: {{ $bon->order->box_count }},
        expCont:  {{ $bon->order->container_count }},
        expMedia: {{ \Illuminate\Support\Js::from(array_map('intval', $expMedia ?: []) + array_fill_keys($mediaKeys, 0)) }},
        actBoxes: {{ old('actual_boxes', $bon->actual_boxes ?? $bon->order->box_count) ?: 0 }},
        actCont:  {{ old('actual_containers', $bon->actual_containers ?? $bon->order->container_count) ?: 0 }},
        actMedia: {{ \Illuminate\Support\Js::from(array_map('intval', $actMedia ?: []) + array_fill_keys($mediaKeys, 0)) }},
        pilot: {{ $bon->order->pilot ? 'true' : 'false' }},
        firstBoxFree: {{ $bon->order->first_box_free ? 'true' : 'false' }},
        orderedTotal: {{ $orderedQuote['total'] }},
        // Ophaalregels en kortingscode staan los van de aantallen, dus die komen
        // vast mee uit de controller. De som van de korting is die van
        // Invoice::couponLineFor(), anders wijkt het gecorrigeerde totaal af van de factuur.
        pickupLines: {{ \Illuminate\Support\Js::from(array_values(array_map(fn ($l) => ['label' => $ll($l['label'])] + $l, array_filter($orderedQuote['lines'], fn ($l) => \App\Support\Pricing::isPickupLine($l) || \App\Support\Pricing::isKeepLine($l))))) }},
        coupon: {{ \Illuminate\Support\Js::from($isSubVisit || ! $bon->order->coupon_code ? null : ['code' => strtoupper(trim($bon->order->coupon_code)), 'discount' => round((float) $bon->order->coupon_discount, 2), 'type' => $bon->order->coupon_type, 'value' => $bon->order->coupon_value !== null ? (float) $bon->order->coupon_value : null]) }},
        get diff() {
            if ((this.actBoxes|0) !== this.expBoxes) return true;
            if ((this.actCont|0)  !== this.expCont)  return true;
            for (const k of Object.keys(this.expMedia)) {
                if ((this.actMedia[k]|0) !== (this.expMedia[k]|0)) return true;
            }
            return false;
        },
        get liveQuote() {
            const boxes = this.actBoxes|0, cont = this.actCont|0;
            const bFirstReg = {{ \App\Support\Pricing::BOX_FIRST }}, bNextReg = {{ \App\Support\Pricing::BOX_NEXT }};
            const bFirst = this.pilot ? 24 : bFirstReg, bNext = this.pilot ? 20 : bNextReg;
            const cFirstReg = {{ \App\Support\Pricing::CONTAINER_FIRST }}, cNextReg = {{ \App\Support\Pricing::CONTAINER_NEXT }};
            const cFirst = this.pilot ? 96 : cFirstReg, cNext = this.pilot ? 36 : cNextReg;
            // Staffel per soort datadrager, dezelfde tabel als Pricing::mediaLine().
            const mTiers = {{ \Illuminate\Support\Js::from(($bon->order->lockedMediaTiers() ?? []) + \App\Support\Pricing::mediaTiers()) }};
            const mTier = (q) => q >= 500 ? 3 : q >= 100 ? 2 : q >= 25 ? 1 : 0;
            const mLabels = this.L.media;
            const mk = (label, qty, unit, regularUnit) => {
                const row = {label, qty, unit, subtotal: unit * qty};
                if (regularUnit > unit) {
                    row.was_unit     = regularUnit;
                    row.was_subtotal = regularUnit * qty;
                }
                return row;
            };
            const lines = [];
            if (boxes > 0) {
                if (this.firstBoxFree) {
                    lines.push(mk(this.L.kennismaking, 1, 0, bFirstReg));
                    if (boxes >= 2) lines.push(mk(this.L.daarnaEerste, 1, bFirst, bFirstReg));
                    if (boxes >= 3) lines.push(mk(this.L.volgendeDozen, boxes-2, bNext, bNextReg));
                } else {
                    lines.push(mk(this.L.eersteDoos, 1, bFirst, bFirstReg));
                    if (boxes >= 2) lines.push(mk(this.L.volgendeDozen, boxes-1, bNext, bNextReg));
                }
            }
            if (cont > 0) {
                lines.push(mk(this.L.eersteCont, 1, cFirst, cFirstReg));
                if (cont >= 2) lines.push(mk(this.L.volgendeCont, cont-1, cNext, cNextReg));
            }
            for (const k of Object.keys(mTiers)) {
                const q = this.actMedia[k]|0;
                if (q > 0) lines.push({...mk(mLabels[k], q, mTiers[k][mTier(q)], mTiers[k][0]), media: true});
            }
            for (const p of this.pickupLines) lines.push({...p});
            // De staffelprijs van datadragers staat als doorgestreepte prijs op de
            // regel zelf en telt niet mee als korting, net als in het overzicht op
            // basis van de bestelling (BonController::show).
            const subtotal             = Math.round(lines.reduce((s,l)=>s+l.subtotal,0) * 100) / 100;
            const subtotalRegular      = Math.round(lines.reduce((s,l)=>s+(l.media ? l.subtotal : (l.was_subtotal ?? l.subtotal)),0) * 100) / 100;
            const discount             = Math.round((subtotalRegular - subtotal) * 100) / 100;
            const discountKennismaking = Math.round(lines.filter(l=>l.unit===0&&l.was_subtotal).reduce((s,l)=>s+l.was_subtotal,0) * 100) / 100;
            const discountPilot        = Math.round((discount - discountKennismaking) * 100) / 100;
            const r2 = (n) => Math.round(n * 100) / 100;
            let coupon = null;
            if (this.coupon && this.coupon.discount > 0) {
                const amount = r2(Math.min(this.coupon.discount, subtotal));
                const base   = r2(lines.filter(l => l.kind !== 'pickup' && l.kind !== 'keep').reduce((s,l)=>s+l.subtotal,0));
                if (amount > 0) {
                    coupon = {code: this.coupon.code, amount};
                    if (this.coupon.type === 'percentage' && this.coupon.value > 0 && base > 0
                        && r2(base * this.coupon.value / 100) === amount) {
                        coupon.pct  = this.coupon.value;
                        coupon.base = base;
                    }
                }
            }
            const net             = r2(subtotal - (coupon ? coupon.amount : 0));
            const vat             = r2(net * 0.21);
            const total           = r2(net + vat);
            return {lines, subtotal: net, subtotalRegular, discount, discountKennismaking, discountPilot, coupon, vat, total};
        },
        fmt(n) { return '€ ' + Number(n).toFixed(2).replace('.', ','); },
    }">
    <form method="POST" action="{{ route('bons.update', $bon) }}" class="space-y-4"
          {{ $locked ? 'onsubmit=return false' : '' }}>
        @csrf @method('PATCH')
        <fieldset {{ $locked ? 'disabled' : '' }} class="space-y-4 {{ $locked ? 'opacity-60 pointer-events-none' : '' }}">

        @if ($errors->any())
            <div class="bg-red-100 border border-red-400 text-red-700 px-3 py-2 text-sm">
                @foreach ($errors->all() as $err) <div>{{ $err }}</div> @endforeach
            </div>
        @endif

        <section>
            <h2 class="font-black mb-3">{{ $T['driver'] }}</h2>
            <select name="driver_id" class="w-full border p-2">
                <option value="">{{ $T['no_driver'] }}</option>
                @foreach ($drivers as $driver)
                    <option value="{{ $driver->id }}" {{ $bon->driver_id == $driver->id ? 'selected' : '' }}>
                        {{ $driver->name }} (****{{ $driver->license_last4 }})
                    </option>
                @endforeach
            </select>
        </section>

        @if ($isSubVisit)
            {{-- Een abonnementsrit. Geen aantallen tellen en geen losse prijs: de
                 klant betaalt het abonnement per 4 weken. Bezorging en retour
                 nemen niets mee, een ophaling leegt de vaste container. --}}
            <section class="bg-blue-50 border-l-4 border-blue-600 p-4">
                <h2 class="font-black mb-1">
                    @if ($bon->mode === 'bezorging') Bezorging 240 L container
                    @elseif ($bon->mode === 'retour') Container ophalen (einde abonnement)
                    @else Ophaling onder abonnement @endif
                </h2>
                <p class="text-sm">
                    Hoort bij abonnement
                    <a href="{{ route('abonnementen.show', $bon->order) }}" class="underline font-mono">{{ $bon->order->order_number }}</a>.
                    @if ($bon->mode === 'bezorging') Wij brengen de verzegelde container. Er wordt niets meegenomen.
                    @elseif ($bon->mode === 'retour') Wij halen de lege container weer op. Er wordt niets vernietigd.
                    @else De vaste 240 L container wordt geleegd en vernietigd volgens DIN 66399.
                    @endif
                </p>
                <p class="text-xs text-gray-600 mt-2">Wordt niet los gefactureerd. De klant betaalt het abonnement per 4 weken.</p>
            </section>
        @endif

        @unless ($isSubVisit)
        <section>
            <h2 class="font-black mb-3">{{ $T['actual_collected'] }}</h2>
            <div x-show="diff" x-cloak class="bg-orange-100 border-l-4 border-orange-500 text-orange-900 px-3 py-2 mb-3 font-bold text-sm flex items-center gap-2">
                <span style="font-size:18px;">⚠</span>
                <span>{{ $T['diff_warning'] }}</span>
            </div>
            <p class="text-xs text-gray-500 mb-2">{{ $T['adjust_hint'] }}</p>
            @php
                $mediaCatalog = array_map(fn ($label) => ['label' => $label], \App\Support\Pricing::MEDIA_LABELS);
                $actualMedia = !empty($bon->actual_media) ? $bon->actual_media : ($bon->order->media_items ?? []);
            @endphp
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-sm font-bold">{{ $T['boxes'] }} <span class="text-xs font-normal text-gray-500">({{ $T['ordered'] }}: {{ $bon->order->box_count }})</span></label>
                    <input type="number" min="0" name="actual_boxes" x-model.number="actBoxes"
                           :class="actBoxes !== expBoxes ? 'border-orange-500 border-2 bg-orange-50' : ''"
                           class="w-full border p-2">
                </div>
                <div>
                    <label class="block text-sm font-bold">{{ $T['roll_containers'] }} <span class="text-xs font-normal text-gray-500">({{ $T['ordered'] }}: {{ $bon->order->container_count }})</span></label>
                    <input type="number" min="0" name="actual_containers" x-model.number="actCont"
                           :class="actCont !== expCont ? 'border-orange-500 border-2 bg-orange-50' : ''"
                           class="w-full border p-2">
                </div>
            </div>
            <div class="grid grid-cols-4 gap-2 mt-3">
                @foreach ($mediaCatalog as $key => $item)
                    <div>
                        <label class="block text-xs font-bold">{{ $ll($item['label']) }} <span class="text-gray-500">({{ $bon->order->media_items[$key] ?? 0 }})</span></label>
                        <input type="number" min="0" name="actual_media[{{ $key }}]"
                               x-model.number="actMedia.{{ $key }}"
                               :class="actMedia.{{ $key }} !== expMedia.{{ $key }} ? 'border-orange-500 border-2 bg-orange-50' : ''"
                               class="w-full border p-1 text-sm">
                    </div>
                @endforeach
            </div>
        </section>
        @endunless

        @if (! $isSubVisit && count($orderedQuote['lines']))
        <h2 class="font-black mb-3">{{ $T['overview'] }}</h2>
        <section class="mb-6 bg-gray-50 border-l-4 border-yellow-400 p-4">
            <h3 class="font-black mb-2">{{ $T['original'] }}
                <span x-show="diff" x-cloak class="text-xs font-normal text-gray-500">· {{ $T['based_on_order'] }}</span>
            </h3>
            <table class="w-full text-sm">
                @foreach ($orderedQuote['lines'] as $line)
                    @continue(\App\Support\Pricing::isCouponLine($line))
                    <tr class="border-b">
                        <td class="py-1">{{ $ll($line['label']) }}</td>
                        <td class="text-right font-mono">
                            {{ $line['qty'] }} × € {{ number_format($line['unit'], 2, ',', '.') }}
                            @if (!empty($line['was_unit']))
                                <span class="line-through text-gray-400 ml-1">€ {{ number_format($line['was_unit'], 2, ',', '.') }}</span>
                            @endif
                        </td>
                        <td class="text-right font-bold font-mono">
                            € {{ number_format($line['was_subtotal'] ?? $line['subtotal'], 2, ',', '.') }}
                        </td>
                    </tr>
                @endforeach
                <tr><td class="pt-2 text-gray-600">{{ ((!empty($orderedQuote['discount']) && $orderedQuote['discount'] > 0) || !empty($orderedQuote['coupon'])) ? $T['subtotal_excl'] : $T['subtotal'] }}</td><td></td>
                    <td class="text-right font-mono pt-2">€ {{ number_format($orderedQuote['subtotal_regular'] ?? $orderedQuote['subtotal'], 2, ',', '.') }}</td></tr>
                @if (!empty($orderedQuote['discount_kennismaking']) && $orderedQuote['discount_kennismaking'] > 0)
                    <tr><td class="text-green-700">{{ $T['discount_intro'] }}</td><td></td>
                        <td class="text-right font-mono text-green-700">− € {{ number_format($orderedQuote['discount_kennismaking'], 2, ',', '.') }}</td></tr>
                @endif
                @if (!empty($orderedQuote['discount_pilot']) && $orderedQuote['discount_pilot'] > 0)
                    <tr><td class="text-green-700">{{ $T['discount_pilot'] }}</td><td></td>
                        <td class="text-right font-mono text-green-700">− € {{ number_format($orderedQuote['discount_pilot'], 2, ',', '.') }}</td></tr>
                @endif
                @if (!empty($orderedQuote['coupon']))
                    @php $c = $orderedQuote['coupon']; @endphp
                    <tr><td class="text-green-700">{{ $T['coupon'] }} {{ $c['code'] }}@if (!empty($c['pct'])) <span class="text-xs text-gray-500 whitespace-nowrap">({{ \App\Support\Pricing::formatPercentage($c['pct']) }}% × € {{ number_format($c['base'], 2, ',', '.') }})</span>@endif</td><td></td>
                        <td class="text-right font-mono text-green-700">− € {{ number_format(abs($c['subtotal']), 2, ',', '.') }}</td></tr>
                @endif
                <tr><td class="text-gray-600">{{ $T['vat'] }}</td><td></td>
                    <td class="text-right font-mono">€ {{ number_format($orderedQuote['vat'], 2, ',', '.') }}</td></tr>
                <tr class="border-t-2 border-black">
                    <td class="pt-2 font-bold">{{ $T['total_incl'] }}</td><td></td>
                    <td class="pt-2 text-right font-bold text-lg font-mono">€ {{ number_format($orderedQuote['total'], 2, ',', '.') }}</td>
                </tr>
            </table>
        </section>

        <section x-show="diff" x-cloak class="mb-6 bg-orange-50 border-l-4 border-orange-500 p-4">
            <h3 class="font-black mb-2 flex items-center gap-2">
                <span style="color:#E67E22;">⚠</span>
                {{ $T['corrected'] }} <span class="text-xs font-normal text-gray-700">· {{ $T['based_on_actual'] }}</span>
            </h3>
            <table class="w-full text-sm">
                <template x-for="(line, i) in liveQuote.lines" :key="i + ':' + line.label">
                    <tr class="border-b">
                        <td class="py-1" x-text="line.label"></td>
                        <td class="text-right font-mono">
                            <span x-text="fmt(line.subtotal)"></span>
                            <span x-show="line.was_subtotal" class="line-through text-gray-400 ml-1" x-text="fmt(line.was_subtotal)"></span>
                        </td>
                        <td class="text-right font-bold font-mono">
                            <span x-text="fmt(line.was_subtotal ?? line.subtotal)"></span>
                        </td>
                    </tr>
                </template>
                <tr><td class="pt-2 text-gray-600" x-text="(liveQuote.discount > 0 || liveQuote.coupon) ? L.subtotaalExcl : L.subtotaal"></td><td></td>
                    <td class="text-right font-mono pt-2" x-text="fmt(liveQuote.subtotalRegular)"></td></tr>
                <tr x-show="liveQuote.discountKennismaking > 0">
                    <td class="text-green-700">{{ $T['discount_intro'] }}</td><td></td>
                    <td class="text-right font-mono text-green-700" x-text="'− ' + fmt(liveQuote.discountKennismaking)"></td></tr>
                <tr x-show="liveQuote.discountPilot > 0">
                    <td class="text-green-700">{{ $T['discount_pilot'] }}</td><td></td>
                    <td class="text-right font-mono text-green-700" x-text="'− ' + fmt(liveQuote.discountPilot)"></td></tr>
                <tr x-show="liveQuote.coupon">
                    <td class="text-green-700">{{ $T['coupon'] }} <span x-text="liveQuote.coupon?.code"></span>
                        <span x-show="liveQuote.coupon?.pct" class="text-xs text-gray-500 whitespace-nowrap"
                              x-text="liveQuote.coupon?.pct ? '(' + String(liveQuote.coupon.pct).replace('.', ',') + '% × ' + fmt(liveQuote.coupon.base) + ')' : ''"></span></td><td></td>
                    <td class="text-right font-mono text-green-700" x-text="liveQuote.coupon ? '− ' + fmt(liveQuote.coupon.amount) : ''"></td></tr>
                <tr><td class="text-gray-600">{{ $T['vat'] }}</td><td></td>
                    <td class="text-right font-mono" x-text="fmt(liveQuote.vat)"></td></tr>
                <tr class="border-t-2 border-black">
                    <td class="pt-2 font-bold">{{ $T['total_incl'] }}</td><td></td>
                    <td class="pt-2 text-right font-bold text-lg font-mono" x-text="fmt(liveQuote.total)"></td>
                </tr>
            </table>
            <p class="text-sm mt-3">
                <strong>{{ $T['difference'] }}:</strong>
                <span class="font-mono font-bold"
                      :class="(liveQuote.total - orderedTotal) > 0 ? 'text-red-700' : 'text-green-700'"
                      x-text="((liveQuote.total - orderedTotal) > 0 ? '+' : '') + fmt(liveQuote.total - orderedTotal)"></span>
                <span x-text="(liveQuote.total - orderedTotal) > 0 ? L.meer : L.minder"></span>
            </p>
        </section>
        @endif

        {{-- Zegels horen bij een gevulde container die wordt opgehaald. Een
             bezorging (lege container brengen) en een retour hebben er geen. --}}
        @if ($isCollecting)
        <section>
            <h2 class="font-black mb-3">{{ $T['seal_numbers'] }}</h2>
            <p class="text-xs text-gray-500 mb-2">{{ $T['seal_hint'] }}</p>
            <textarea name="seals" rows="4" class="w-full border p-2 font-mono"
                      placeholder="SEAL-000123&#10;SEAL-000124">{{ old('seals', $bon->seals->pluck('seal_number')->implode("\n")) }}</textarea>
        </section>
        @endif

        <section>
            <h2 class="font-black mb-3">{{ $T['notes'] }}</h2>
            <textarea name="notes" rows="3" class="w-full border p-2">{{ old('notes', $bon->notes) }}</textarea>
        </section>

        <section>
            <h2 class="font-black mb-3">{{ $T['signatures'] }}</h2>
            {{-- Alleen de klant tekent hier. De chauffeur-handtekening komt automatisch uit het chauffeur-profiel. --}}
            <div>
                <div x-data="{ waived: {{ old('signature_waived', $bon->handtekeningKwijtgescholden()) ? 'true' : 'false' }} }">
                    <label class="block text-sm font-bold mb-2">{{ $T['customer'] }} · {{ $bon->order->customer_name }}</label>
                    @if ($bon->customer_signature_path)
                        <div class="border border-green-600 bg-green-50 p-2 text-center">
                            <img src="{{ route('bons.signature', ['bon' => $bon, 'role' => 'customer']) }}" alt="customer signature" style="max-height:120px;margin:0 auto;display:block;">
                            <div class="text-xs text-green-800 mt-1 font-bold uppercase">{{ $T['signed_check'] }}</div>
                        </div>
                        <button type="button" class="text-xs underline mt-1" onclick="document.getElementById('sig-cust-wrap').style.display='block';this.style.display='none';">{{ $T['sign_again'] }}</button>
                    @elseif ($bon->handtekeningKwijtgescholden())
                        {{-- De klant kon niet tekenen. De vastgelegde reden staat hier in plaats van de krabbel. --}}
                        <div class="border border-amber-600 bg-amber-50 p-2">
                            <div class="text-xs text-amber-900 font-bold uppercase">{{ $T['waiver_badge'] }}</div>
                            <div class="text-sm mt-1 whitespace-pre-line">{{ $bon->customer_signature_waiver_reason }}</div>
                            <div class="text-xs text-amber-800 mt-1">
                                {{ $T['waiver_by'] }} {{ $bon->customer_signature_waived_by ?? '—' }} ·
                                {{ $bon->customer_signature_waived_at?->format('d-m-Y H:i') }}
                            </div>
                        </div>
                    @endif

                    {{-- Tekenvlak en override sluiten elkaar uit, één van beide sluit de bon af. --}}
                    <div x-show="!waived" style="{{ $bon->handtekeningKwijtgescholden() ? 'display:none;' : '' }}">
                        <div id="sig-cust-wrap" style="{{ $bon->customer_signature_path ? 'display:none;' : '' }}">
                            {{-- Tekenen gebeurt in een schermvullend vlak: op de pagina zelf
                                 liet Chrome op Android de pagina meeschuiven tijdens het tekenen. --}}
                            <button type="button" id="sig-open" class="w-full border border-black bg-white flex items-center justify-center" style="height:160px;">
                                <img id="sig-preview" alt="" style="display:none;max-height:150px;max-width:100%;">
                                <span id="sig-placeholder" class="text-gray-500 font-bold">{{ $T['tap_to_sign'] }}</span>
                            </button>
                            <div class="flex gap-2 mt-1">
                                <button type="button" id="sig-clear-inline" class="text-xs underline">{{ $T['clear'] }}</button>
                            </div>
                        </div>
                    </div>

                    <div id="sig-overlay" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;z-index:1000;background:#fff;flex-direction:column;padding:12px;overscroll-behavior:contain;touch-action:none;">
                        <div class="flex gap-2 mb-2">
                            <button type="button" id="sig-cancel" class="border border-black px-4 py-3 text-sm">{{ $T['cancel'] }}</button>
                            <button type="button" id="sig-clear" class="border border-black px-4 py-3 text-sm">{{ $T['clear'] }}</button>
                            <button type="button" id="sig-done" class="flex-1 bg-black text-yellow-400 px-4 py-3 font-bold uppercase">{{ $T['done'] }}</button>
                        </div>
                        <div class="text-sm font-bold mb-1">{{ $T['customer'] }} · {{ $bon->order->customer_name }}</div>
                        <canvas id="sig-customer" class="border border-black bg-white" style="touch-action:none;-ms-touch-action:none;user-select:none;-webkit-user-select:none;display:block;width:100%;flex:1 1 auto;min-height:0;"></canvas>
                    </div>
                    <input type="hidden" name="customer_signature" id="sig-customer-data">

                    {{-- Heeft de klant al echt getekend, dan is de override niet aan de orde. --}}
                    @if (! $bon->customer_signature_path)
                    <label class="flex items-start gap-2 mt-2 text-sm">
                        <input type="checkbox" name="signature_waived" value="1" x-model="waived" class="mt-1">
                        <span class="font-bold">{{ $T['cannot_sign'] }}</span>
                    </label>
                    <div x-show="waived" x-cloak class="mt-2">
                        <label class="block text-xs font-bold mb-1">{{ $T['waiver_reason'] }}</label>
                        <textarea name="waiver_reason" rows="4" class="w-full border p-2"
                                  x-bind:required="waived"
                                  placeholder="{{ $T['waiver_ph'] }}">{{ old('waiver_reason', $bon->customer_signature_waiver_reason) }}</textarea>
                        <p class="text-xs text-gray-500 mt-1">{{ $T['waiver_hint'] }}</p>
                    </div>
                    @endif
                </div>
            </div>
            <p class="text-xs text-gray-500 mt-2">{{ $T['sign_note'] }}</p>
        </section>

        <div class="border-t pt-4 flex gap-3">
            @if (!$locked)
                <button type="submit" class="bg-black text-yellow-400 px-4 py-2 font-bold uppercase">{{ $T['confirm_email'] }}</button>
            @endif
        </div>
        </fieldset>
    </form>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/signature_pad@4/dist/signature_pad.umd.min.js"></script>
    <script>
    (function () {
        var cCanvas = document.getElementById('sig-customer');
        if (!cCanvas) return;

        var overlay     = document.getElementById('sig-overlay');
        var hidden      = document.getElementById('sig-customer-data');
        var preview     = document.getElementById('sig-preview');
        var placeholder = document.getElementById('sig-placeholder');
        var root        = document.documentElement;

        window.sigCustomer = new SignaturePad(cCanvas, { penColor: '#0A0A0A', backgroundColor: '#FFFFFF' });

        // Wat er al getekend is, zodat opnieuw openen de krabbel terugzet.
        var saved = null;
        var pageY = 0;

        // Het tekenvlak krijgt bij het openen een vaste maat. Klapt de adresbalk
        // daarna in of uit, dan rekt het canvas niet mee en blijft de lijn onder de vinger.
        function fitCanvas() {
            cCanvas.style.flex   = '1 1 auto';
            cCanvas.style.height = '';
            var rect = cCanvas.getBoundingClientRect();
            if (rect.width < 1 || rect.height < 1) return;
            var ratio = Math.max(window.devicePixelRatio || 1, 1);
            cCanvas.style.flex   = 'none';
            cCanvas.style.height = rect.height + 'px';
            cCanvas.width  = Math.round(rect.width  * ratio);
            cCanvas.height = Math.round(rect.height * ratio);
            cCanvas.getContext('2d').scale(ratio, ratio);
        }

        function openPad() {
            var active = document.activeElement;
            if (active && active.blur) active.blur();
            pageY = window.scrollY;
            root.style.overflow = 'hidden';
            document.body.style.overflow = 'hidden';
            overlay.style.display = 'flex';
            requestAnimationFrame(function () {
                fitCanvas();
                sigCustomer.clear();
                if (saved) sigCustomer.fromData(saved);
            });
        }

        function closePad() {
            overlay.style.display = 'none';
            root.style.overflow = '';
            document.body.style.overflow = '';
            window.scrollTo(0, pageY);
        }

        function showPreview(dataUrl) {
            hidden.value = dataUrl || '';
            preview.src = dataUrl || '';
            preview.style.display = dataUrl ? 'block' : 'none';
            placeholder.style.display = dataUrl ? 'none' : '';
        }

        // Niets in het tekenvlak mag scrollen of zoomen.
        ['touchstart', 'touchmove', 'touchend'].forEach(function (type) {
            overlay.addEventListener(type, function (e) {
                if (e.target === cCanvas && e.cancelable) e.preventDefault();
            }, { passive: false });
        });
        overlay.addEventListener('touchmove', function (e) {
            if (e.cancelable) e.preventDefault();
        }, { passive: false });

        document.getElementById('sig-open').addEventListener('click', openPad);
        document.getElementById('sig-cancel').addEventListener('click', closePad);
        document.getElementById('sig-clear').addEventListener('click', function () { sigCustomer.clear(); });
        document.getElementById('sig-done').addEventListener('click', function () {
            if (sigCustomer.isEmpty()) {
                saved = null;
                showPreview('');
            } else {
                saved = sigCustomer.toData();
                showPreview(sigCustomer.toDataURL('image/png'));
            }
            closePad();
        });
        document.getElementById('sig-clear-inline').addEventListener('click', function () {
            saved = null;
            sigCustomer.clear();
            showPreview('');
        });
    })();
    </script>
@endsection
