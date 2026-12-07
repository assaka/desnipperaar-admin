<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\OrderCreated;
use App\Mail\SalesAlert;
use App\Models\Bon;
use App\Models\Customer;
use App\Models\Coupon;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class OrderController extends Controller
{
    public function store(Request $request)
    {
        // Honeypot — bot-filled field from the static form.
        if (filled($request->input('website'))) {
            return response()->json(['ok' => true], 201);
        }

        // Het bestelformulier stuurde de postcode jarenlang onder de naam
        // "plaats", terwijl "stad" de plaatsnaam droeg. Dezelfde sleutel betekent
        // op /api/subscription en /api/offerte juist wél een plaatsnaam, dus de
        // naam loog en per route iets anders. De site stuurt hem nu als
        // "postcode".
        //
        // Hier alleen normaliseren en niet hernoemen: zolang oude pagina's in een
        // browsercache nog "plaats" sturen moeten die blijven werken, en de rest
        // van deze controller blijft zo ongewijzigd. Weghalen kan zodra de logs
        // een tijd geen "plaats" zonder "postcode" meer laten zien.
        if (filled($request->input('postcode')) && blank($request->input('plaats'))) {
            $request->merge(['plaats' => $request->input('postcode')]);
        }

        $data = $request->validate([
            'naam'       => 'required|string|max:255',
            'bedrijf'    => 'nullable|string|max:255',
            'email'      => 'required|email',
            'telefoon'   => 'required|string|max:50',
            'adres'      => 'nullable|string|max:255',
            'straat'     => 'required|string|max:255',
            'huisnummer' => 'required|string|max:20',
            'stad'       => 'required|string|max:100',
            'plaats'     => 'required|string|max:10|regex:/^\d{4}\s?[A-Za-z]{2}$/',
            'branche'    => 'nullable|string|max:100',
            // Vrije attributiekeuze van het bestelformulier. Alleen ter informatie
            // in de notities, dus geen eigen kolom en geen vaste lijst.
            'gevonden_via' => 'nullable|string|max:100',
            'type'       => 'nullable|string|max:200',
            'volume'     => 'nullable|string|max:500',
            'locatie'    => 'nullable|string|max:200',
            'termijn'    => 'nullable|string|max:100',
            'bericht'    => 'nullable|string|max:5000',
            'akkoord'    => 'nullable',
            'boxes'          => 'nullable|integer|min:0|max:500',
            'containers'     => 'nullable|integer|min:0|max:50',
            // Container langer laten staan: extra rit + huur per maand. Alleen
            // geldig met minstens één container, zie hieronder.
            'container_keep' => 'nullable|in:0,1,true,false',
            'media_json'     => 'nullable|string|max:2000',
            'first_box_free' => 'nullable|in:0,1,true,false',
            'coupon_code'    => 'nullable|string|max:50',
            'lang'           => 'nullable|in:nl,en,fr,es',
            'ophaal_keuze'   => 'nullable|string|max:60',
            'ophaal_km'      => 'nullable|integer|min:0|max:400',
            'ophaal_kosten'  => 'nullable|numeric|min:0|max:1000',
            // Afwijkend ophaaladres. Het bestelformulier zet deze velden alleen
            // aan als de klant het vinkje omzet, dus hier allemaal nullable: een
            // gewone bestelling stuurt ze niet mee.
            'ophaal_postcode'   => 'nullable|string|max:10|regex:/^\d{4}\s?[A-Za-z]{2}$/',
            'ophaal_straat'     => 'nullable|string|max:255',
            'ophaal_huisnummer' => 'nullable|string|max:20',
            'ophaal_stad'       => 'nullable|string|max:100',
            'ophaal_adres'      => 'nullable|string|max:255',
        ], [], [
            // De regel heet intern nog 'plaats', maar het formulierveld heet
            // postcode. Zonder deze vertaling krijgt de bezoeker "The plaats
            // field is required" te zien bij een veld dat Postcode heet.
            'plaats' => 'postcode',
            'stad'   => 'plaats',
        ]);

        $locale = in_array($data['lang'] ?? null, ['nl', 'en', 'fr', 'es'], true) ? $data['lang'] : 'nl';

        // Postcode extraction — from "plaats" field which may contain city+postcode.
        // Capture digits + letters separately so we keep the full NL format (e.g. 1034AB).
        $postcode = null;
        if (preg_match('/\b(\d{4})\s?([A-Za-z]{0,2})\b/', $data['plaats'] ?? '', $m)) {
            $postcode = $m[1] . strtoupper($m[2] ?? '');
        }
        $numeric = (int) substr($postcode ?? '', 0, 4);
        $pilot   = config('desnipperaar.pilot.enabled')
                && $numeric >= config('desnipperaar.pilot.postcode_start')
                && $numeric <= config('desnipperaar.pilot.postcode_end');

        // Afwijkend ophaaladres. Alleen aanhouden als er een postcode én een
        // straat bij zitten: zonder postcode kan de planning er niets mee en
        // zonder straat staat er een half adres op de ophaalbon. Is het niet
        // compleet, dan blijven de kolommen leeg en is het klantadres weer het
        // ophaaladres, precies zoals voor deze optie bestond.
        $altPostcode = null;
        if (preg_match('/\b(\d{4})\s?([A-Za-z]{2})\b/', $data['ophaal_postcode'] ?? '', $mp)) {
            $altPostcode = $mp[1] . strtoupper($mp[2]);
        }
        $altAddress = trim($data['ophaal_adres'] ?? '')
            ?: trim(($data['ophaal_straat'] ?? '') . ' ' . ($data['ophaal_huisnummer'] ?? ''));
        $altCity = trim($data['ophaal_stad'] ?? '');
        $hasAltPickup = $altPostcode !== null && $altAddress !== '';

        $loc = strtolower($data['locatie'] ?? '');
        $mode = str_contains($loc, 'brengen') ? 'breng'
              : (str_contains($loc, 'mobiel')  ? 'mobiel' : 'ophaal');

        // Pickup cost. The static site sends the road distance (ophaal_km) and the
        // chosen option (ophaal_keuze = 'spoed'|'sooner'|'free'); we recompute the
        // amount server-side so the client can never dictate the price.
        //
        // Spoed betaalt de kilometers net zo goed als "sooner", plus een vaste
        // toeslag. Het is een extra dienst bovenop het rijden en geen ander tarief
        // voor datzelfde rijden, vergelijkbaar met expreslevering.
        $pickupKm     = isset($data['ophaal_km']) && $data['ophaal_km'] !== '' ? (int) $data['ophaal_km'] : null;
        $choice       = $data['ophaal_keuze'] ?? '';
        $pickupChoice = in_array($choice, ['spoed', 'sooner'], true) ? $choice : 'free';

        // Mag spoed hier verkocht worden? In de regiostand alleen binnen de
        // gratis straal. Is de afstand onbekend, dan mag het niet: een toeslag
        // rekenen omdat een geocodering mislukte is de verkeerde kant om.
        //
        // Wat niet mag valt terug op 'sooner'. De klant wilde snel geholpen
        // worden en dat kan, alleen rekenen wij geen toeslag die wij hem daar
        // nergens hebben aangeboden.
        $rushMode = config('desnipperaar.pickup.rush_mode');
        $rushAllowed = match ($rushMode) {
            'all'    => true,
            'region' => $pickupKm !== null && $pickupKm <= \App\Support\Pricing::freeKm(),
            default  => false,
        };

        if ($pickupChoice === 'spoed' && ! $rushAllowed) {
            $pickupChoice = 'sooner';
        }

        // Voorbij free_wait_max_km levert wachten geen gratis rit op. Wat de
        // pagina ook stuurt, 'free' wordt hier 'sooner', zodat de kilometerprijs
        // geldt (tenzij een vrijstelling hem wegstreept) en de planning geen
        // wachttijd oplegt die niets oplevert.
        if ($pickupChoice === 'free' && \App\Support\Pricing::beyondFreeWait($pickupKm)) {
            $pickupChoice = 'sooner';
        }

        // De som zelf staat verderop, na de coupon: boven het drempelbedrag
        // vervalt de kilometerprijs, en dat drempelbedrag is het goederen-
        // subtotaal na korting. Hier is dat nog niet bekend.

        // Volume line dropped — box_count / container_count / media_items carry the same info structurally.
        $notes = collect([
            !empty($data['bedrijf']) ? 'Bedrijf: '  . $data['bedrijf']  : null,
            !empty($data['branche']) ? 'Branche: '  . $data['branche']  : null,
            !empty($data['gevonden_via']) ? 'Gevonden via: ' . $data['gevonden_via'] : null,
            !empty($data['type'])    ? 'Type: '     . $data['type']     : null,
            !empty($data['termijn']) ? 'Termijn: '  . $data['termijn']  : null,
            !empty($data['bericht']) ? "\n"         . $data['bericht']  : null,
        ])->filter()->implode("\n");

        // Parse cart payload from the webshop-style /order page.
        $mediaItems = null;
        if (!empty($data['media_json'])) {
            $decoded = json_decode($data['media_json'], true);
            if (is_array($decoded)) {
                $mediaItems = array_filter($decoded, fn ($v) => is_numeric($v) && $v > 0);
            }
        }

        // Persist/update the customer record so they appear in the admin klanten-lijst.
        $customer = Customer::firstOrCreate(
            ['email' => strtolower(trim($data['email']))],
            [
                'name'     => $data['naam'],
                'company'  => $data['bedrijf'] ?? null,
                'phone'    => $data['telefoon'],
                'address'  => $data['adres']   ?? null,
                'postcode' => $postcode,
                'city'     => $data['stad']    ?? null,
                'branche'  => $data['branche'] ?? null,
                'locale'   => $locale,
            ]
        );
        // On subsequent orders, fill in any missing details we did not have before.
        $customer->fill(array_filter([
            'company'  => $customer->company  ?: ($data['bedrijf'] ?? null),
            'phone'    => $customer->phone    ?: $data['telefoon'],
            'address'  => $customer->address  ?: ($data['adres'] ?? null),
            'postcode' => $customer->postcode ?: $postcode,
            'city'     => $customer->city     ?: ($data['stad'] ?? null),
            'branche'  => $customer->branche  ?: ($data['branche'] ?? null),
            'locale'   => $locale,
        ]))->save();

        // De kortingscode uit het bestelformulier.
        //
        // Tot nu toe werd hier alleen times_used opgehoogd en landde de code
        // nergens: de klant zag zijn korting in het winkelwagentje, de order in de
        // admin wist er niets van en de factuur dus ook niet. Iemand moest hem met
        // de hand alsnog toekennen, en dat gebeurde soms dagen later of helemaal
        // niet.
        //
        // Twee dingen moeten kloppen met wat de klant op /order zag, anders belooft
        // het scherm iets anders dan de factuur:
        //
        //  - de grondslag is het bedrag van de goederen, zonder ophaalkosten. Het
        //    winkelwagentje trekt de korting van het artikelsubtotaal af en zet de
        //    ophaalkosten er daarna bovenop. Die rit is doorbelaste kilometers, geen
        //    dienst waar een actiecode korting op geeft.
        //  - een kortingscode vervangt de pilotkorting. Hoogstens één korting, dat
        //    is de regel op de pagina, dus wie een code invult krijgt de
        //    Amsterdam-korting niet er nog eens bovenop.
        $kennismaking = $this->isKennismakingEligible($data);

        // Minimaal bestelbedrag, op de lijstprijs vóór staffel, kennismaking en
        // kortingscode. Het winkelwagentje op /order blokkeert dit al; dit vangt
        // een verouderde pagina of een los verzoek af.
        $minOrder = \App\Support\Pricing::minOrder();
        if ($minOrder > 0) {
            $regular = (float) \App\Support\Pricing::snapshot(
                (int) ($data['boxes'] ?? 0),
                (int) ($data['containers'] ?? 0),
                $mediaItems,
                false,
                false,
            )['subtotal_regular'];
            if ($regular < $minOrder) {
                $amount = number_format($minOrder, 2, ($data['lang'] ?? 'nl') === 'en' ? '.' : ',', '');
                $msg = match ($data['lang'] ?? 'nl') {
                    'en'    => "The minimum order is € {$amount} excl. VAT, before discount.",
                    'fr'    => "La commande minimum est de {$amount} € HT, avant remise.",
                    'es'    => "El pedido mínimo es de € {$amount} sin IVA, antes de descuento.",
                    default => "Het minimale bestelbedrag is € {$amount} ex btw, vóór korting.",
                };
                return response()->json(['error' => $msg, 'message' => $msg, 'errors' => ['min_order' => [$msg]]], 422);
            }
        }

        $coupon         = ! empty($data['coupon_code']) ? Coupon::findByCode($data['coupon_code']) : null;
        $couponBase     = 0.0;
        $couponDiscount = 0.0;

        if ($coupon) {
            $couponBase = (float) \App\Support\Pricing::snapshot(
                (int) ($data['boxes'] ?? 0),
                (int) ($data['containers'] ?? 0),
                $mediaItems,
                false,          // pilot uit, de code neemt zijn plaats in
                $kennismaking,
                0.0,            // ophaalkosten tellen niet mee in de grondslag
                0.0,
            )['subtotal'];

            $couponDiscount = $coupon->isValid($couponBase)
                ? round($coupon->discountFor($couponBase), 2)
                : 0.0;

            // Een code die niets oplevert (verlopen, uitgeput, onder het
            // minimumbedrag of een lege order) hoort niet op de order te staan en
            // telt ook niet als gebruik.
            if ($couponDiscount <= 0) {
                $coupon = null;
            }
        }

        // Grondslag voor de vrijstelling op de ophaalkosten: de goederen ex btw,
        // na korting. Met opzet zonder de ophaalkosten zelf, anders zou die rit
        // zijn eigen vrijstelling mede verdienen. Het winkelwagentje op /order
        // rekent met exact dezelfde som, dus wat de klant zag staat er ook op de
        // factuur.
        $goodsSubtotal = $coupon
            ? round($couponBase - $couponDiscount, 2)
            : (float) \App\Support\Pricing::snapshot(
                (int) ($data['boxes'] ?? 0),
                (int) ($data['containers'] ?? 0),
                $mediaItems,
                $pilot,
                $kennismaking,
                0.0,
                0.0,
            )['subtotal'];

        // Meerijden op een open rit. De pagina stuurt 'route' als hij een
        // passende rit vond; wij zoeken hem hier zelf opnieuw op het
        // ophaaladres, want de klant mag niet zelf een gratis rit claimen. Past
        // hij (niet meer), bijvoorbeeld omdat de rit intussen dicht is, dan valt
        // hij terug op gratis na de wachttijd: dat is wat hij zonder de rit ook
        // zonder kosten had gekregen.
        $routeRun = null;
        if ($choice === 'route') {
            $hit = \App\Models\RouteRun::matchFor($hasAltPickup ? $altPostcode : $postcode);
            if ($hit) {
                $routeRun = $hit['run'];
                $pickupChoice = 'route';
            }
        }

        $pickupCost    = $pickupChoice === 'route'
            ? 0.0
            : \App\Support\Pricing::pickupCost($pickupKm, $pickupChoice !== 'free', $goodsSubtotal, (int) ($data['boxes'] ?? 0));
        $pickupRushFee = \App\Support\Pricing::pickupRushFee($pickupChoice === 'spoed');

        $order = Order::create([
            'order_number'       => Order::generateOrderNumber(),
            'customer_id'        => $customer->id,
            'customer_name'      => $data['naam'],
            'customer_email'     => $data['email'],
            'customer_phone'     => $data['telefoon'],
            'customer_address'   => $data['adres'] ?? null,
            'customer_postcode'  => $postcode,
            // Geen terugval op 'plaats' meer: dat veld draagt een postcode, geen
            // plaatsnaam, dus die terugval zou een postcode als stad opslaan.
            // 'stad' is verplicht, dus er valt niets terug te vallen.
            'customer_city'      => $data['stad'] ?? null,
            // Leeg zolang er opgehaald wordt op het adres van de klant zelf.
            'pickup_address'     => $hasAltPickup ? $altAddress : null,
            'pickup_postcode'    => $hasAltPickup ? $altPostcode : null,
            'pickup_city'        => $hasAltPickup ? ($altCity ?: null) : null,
            'locale'             => $locale,
            'customer_reference' => $customer->reference,
            'delivery_mode'      => $mode,
            'box_count'          => (int) ($data['boxes']      ?? 0),
            'container_count'    => (int) ($data['containers'] ?? 0),
            'container_keep'     => (int) ($data['containers'] ?? 0) > 0
                && in_array($data['container_keep'] ?? null, ['1', 'true', 1, true], true),
            'media_items'        => $mediaItems ?: null,
            'notes'              => $notes ?: null,
            'state'              => Order::STATE_NIEUW,
            'pilot'              => $coupon ? false : $pilot,
            'first_box_free'     => $kennismaking,
            'pickup_cost'        => $pickupCost,
            'pickup_rush_fee'    => $pickupRushFee > 0 ? $pickupRushFee : null,
            'pickup_km'          => $pickupKm,
            'pickup_choice'      => $pickupChoice,
            'route_run_id'       => $routeRun?->id,
            'coupon_code'        => $coupon ? strtoupper(trim($coupon->code)) : null,
            'coupon_discount'    => $coupon ? $couponDiscount : null,
            'coupon_applied_at'  => $coupon ? now() : null,
            'coupon_type'        => $coupon?->type,
            'coupon_value'       => $coupon?->value,
            'coupon_base'        => $coupon ? $couponBase : null,
        ]);

        // Pas tellen als de code ook echt op een order staat. Een code die is
        // afgewezen mag geen tik van zijn maximum aantal gebruiken kosten.
        $coupon?->incrementUsage();

        // Bon is intentionally NOT created here — it's only created once admin plans the pickup.

        try {
            Mail::to($order->customer_email)->send(new OrderCreated($order));
        } catch (\Throwable $e) {
            report($e);
        }

        try {
            Mail::send(new SalesAlert($order, 'new_order'));
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'ok' => true,
            'order_number' => $order->order_number,
            'kennismaking_applied' => (bool) $order->first_box_free,
        ], 201);
    }

    /**
     * Kennismaking is granted only when:
     *  - customer requested it (first_box_free flag)
     *  - the email has not been seen before in any previous Order
     * Independent of pilot-korting.
     */
    private function isKennismakingEligible(array $data): bool
    {
        if (!($data['first_box_free'] ?? false)) return false;

        $email = strtolower(trim($data['email']));
        $customer = Customer::whereRaw('LOWER(email) = ?', [$email])->first();
        if (!$customer) return true;  // new customer — eligible

        return !$customer->orders()->exists();
    }
}
