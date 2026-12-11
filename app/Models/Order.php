<?php

namespace App\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasFactory;

    const TYPE_DIRECT        = 'direct';
    const TYPE_QUOTE         = 'quote';
    const TYPE_ABONNEMENT    = 'abonnement';

    /**
     * Wij brengen een container naar de klant. Een eigen type en geen
     * delivery_mode-waarde, want 'breng' betekent hier al de brengservice,
     * waarbij de KLANT materiaal bij ons brengt. Dat is de andere richting, en
     * het stond ook zo op de bon afgedrukt.
     */
    const TYPE_BEZORGING     = 'bezorging';

    /** delivery_mode: hoe het materiaal bij ons komt, niet hoe de container komt. */
    const DELIVERY_BRENG  = 'breng';   // klant brengt zelf (brengservice)
    const DELIVERY_OPHAAL = 'ophaal';

    /**
     * Looptijd en frequentie van een abonnement. De labels staan hier en niet in
     * de views, omdat lijst, detailpagina en mail dezelfde tekst moeten tonen.
     * De sleutels komen één op één van het aanvraagformulier op desnipperaar.nl.
     */
    /** Looptijden die op het aanvraagformulier gekozen kunnen worden. */
    const SUB_TERMS = [
        'flex' => 'Flex (min. 3 maanden, daarna maandelijks)',
        'vast' => 'Vast (12 maanden)',
        'jaar' => 'Jaarbetaling (12 maanden vooruit)',
    ];

    /**
     * Losse maandtermijn zonder minimum. Hier komt een Vast of Jaar terecht na
     * afloop van de eerste twaalf maanden, want de site belooft dat het daarna
     * maandelijks doorloopt en op elk moment stopgezet kan worden. Bewust geen
     * onderdeel van SUB_TERMS: niemand kiest dit bij de aanvraag, je groeit
     * erin.
     */
    const SUB_TERM_MONTHLY = 'maandelijks';

    const SUB_TERM_LABELS = self::SUB_TERMS + [
        self::SUB_TERM_MONTHLY => 'Maandelijks (na de eerste termijn, altijd opzegbaar, voordeeltarief)',
    ];

    const SUB_FREQS = [
        '4w'  => '1x per 4 weken',
        '2w'  => '1x per 2 weken',
        '1w'  => '1x per week',
        '2pw' => '2x per week',
    ];

    const STATE_NIEUW        = 'nieuw';
    const STATE_BEVESTIGD    = 'bevestigd';
    const STATE_OPGEHAALD    = 'opgehaald';
    const STATE_VERNIETIGD   = 'vernietigd';
    const STATE_AFGESLOTEN   = 'afgesloten';

    /**
     * Gaat niet door. Bewust een eigen toestand en niet "afgesloten": afgesloten
     * betekent dat het werk klaar is, geannuleerd dat het nooit is gebeurd. Dat
     * verschil telt in de lijst, in de planning en in de boekhouding.
     */
    const STATE_GEANNULEERD  = 'geannuleerd';

    protected $fillable = [
        'order_number',
        'quote_reference',
        'reply_ref',
        'type',
        'customer_id',
        'created_by_user_id',
        'customer_name',
        'customer_email',
        'customer_phone',
        'customer_address',
        'customer_postcode',
        'customer_city',
        // Leeg zodra het ophaaladres gelijk is aan dat van de klant. Zie
        // pickupLocation().
        'pickup_address',
        'pickup_postcode',
        'pickup_city',
        'lat',
        'lon',
        'geocoded_at',
        'locale',
        'customer_reference',
        'delivery_mode',
        'box_count',
        'container_count',
        'container_keep',
        'container_keep_since',
        'container_collected_on',
        'media_items',
        'notes',
        'state',
        'canceled_at',
        'cancel_reason',
        // OBSOLEET, zie config/desnipperaar.php → pilot. Staat op oude orders nog
        // op true en blijft daar staan, zodat hun papier klopt. Nieuwe orders
        // krijgen hem niet meer.
        'pilot',
        'pickup_date',
        'pickup_window',
        'pickup_note',
        'pickup_planned_by_customer_at',
        'pickup_plan_invited_at',
        'pickup_receipt_confirmed_at',
        'pickup_receipt_moment',
        'pickup_receipt_answer',
        'pickup_receipt_note',
        'review_requested_at',
        'review_requested_via',
        'duration_minutes',
        'first_box_free',
        'pickup_cost',
        'pickup_km',
        'pickup_choice',
        'route_run_id',
        'pickup_rush_fee',
        'pickup_reminder_sent_at',
        'quoted_amount_excl_btw',
        'quote_body',
        'quote_lines',
        'quote_sent_at',
        'quote_valid_until',
        'quote_accepted_at',
        'quote_acceptance_ip',
        'quote_token',
        'sub_term',
        'sub_freq',
        'sub_pickup_weekday',
        'sub_price_excl_btw',
        'sub_active_from',
        'sub_term_started_on',
        'sub_renewal_notified_at',
        'sub_terminated_at',
        'sub_ends_on',
        'sub_last_invoiced_period',
        'sub_billing_provider',
        'sub_billing_ref',
        'public_token',
        'group_deal_id',
        'subscription_order_id',
        'subscription_scheduled_for',
        'is_organizer',
        'quote_locked',
        'price_snapshot',
        'coupon_code',
        'coupon_discount',
        'coupon_applied_at',
        'coupon_type',
        'coupon_value',
        'coupon_base',
        'confirmation_stale',
    ];

    protected $casts = [
        'media_items' => 'array',
        'quote_lines' => 'array',
        'pilot' => 'boolean',
        'first_box_free' => 'boolean',
        'pickup_date' => 'date',
        'quote_sent_at' => 'datetime',
        'quote_valid_until' => 'date',
        'quote_accepted_at' => 'datetime',
        'quoted_amount_excl_btw' => 'decimal:2',
        'sub_price_excl_btw' => 'decimal:2',
        'sub_active_from' => 'date',
        'sub_term_started_on' => 'date',
        'sub_renewal_notified_at' => 'datetime',
        'sub_terminated_at' => 'datetime',
        'pickup_reminder_sent_at' => 'datetime',
        'canceled_at' => 'datetime',
        'sub_ends_on' => 'date',
        'sub_last_invoiced_period' => 'date',
        'subscription_scheduled_for' => 'date',
        'sub_pickup_weekday' => 'integer',
        'pickup_cost' => 'decimal:2',
        'pickup_rush_fee' => 'decimal:2',
        'pickup_km' => 'integer',
        'coupon_discount' => 'decimal:2',
        'coupon_applied_at' => 'datetime',
        'coupon_value' => 'decimal:2',
        'coupon_base' => 'decimal:2',
        'confirmation_stale' => 'boolean',
        'lat' => 'float',
        'lon' => 'float',
        'geocoded_at' => 'datetime',
        'pickup_planned_by_customer_at' => 'datetime',
        'pickup_plan_invited_at' => 'datetime',
        'pickup_receipt_confirmed_at' => 'datetime',
        'review_requested_at' => 'datetime',
        'box_count' => 'integer',
        'container_count' => 'integer',
        'container_keep' => 'boolean',
        'container_keep_since' => 'date',
        'container_collected_on' => 'date',
        'duration_minutes' => 'integer',
        'is_organizer' => 'boolean',
        'quote_locked' => 'boolean',
        'price_snapshot' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            if (empty($order->reply_ref)) {
                $order->reply_ref = self::generateReplyRef();
            }
            // Het token bestond pas zodra de admin een ophaling bevestigde.
            // De planpagina zit eerder in de reis: de klant kiest zijn moment
            // meteen na het bestellen. Daarom krijgt elke order het token bij
            // het aanmaken, zodat elke mail erover kan linken.
            if (empty($order->public_token)) {
                $order->public_token = \Illuminate\Support\Str::random(40);
            }
        });
    }

    /** Opaque, collision-checked reply reference (lowercase [a-z0-9], 10 chars). */
    public static function generateReplyRef(): string
    {
        do {
            $ref = \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(10));
        } while (self::where('reply_ref', $ref)->exists());

        return $ref;
    }

    /** Guarantee a reply reference exists (backfills legacy rows lazily) and return it. */
    public function ensureReplyRef(): string
    {
        if (empty($this->reply_ref)) {
            $this->reply_ref = self::generateReplyRef();
            $this->saveQuietly();
        }

        return $this->reply_ref;
    }

    /** The subject tag replies must keep for the inbound matcher, e.g. "[ref:a1b2c3d4e5]". */
    public function replyTag(): string
    {
        return '[ref:'.$this->ensureReplyRef().']';
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** Resolve the user whose name/email should appear as From: on mails about this order. */
    public function senderUser(): ?User
    {
        return $this->createdBy ?? User::orderBy('id')->first();
    }

    public function bons()
    {
        return $this->hasMany(Bon::class);
    }

    /**
     * Bij een abonnement hoort per vernietiging een certificaat, dus meerdere.
     * Een losse order heeft er hooguit één; certificate() blijft daarvoor
     * bestaan zodat bestaande schermen niet hoeven te weten welk geval het is.
     */
    public function certificates()
    {
        return $this->hasMany(Certificate::class);
    }

    public function certificate()
    {
        return $this->hasOne(Certificate::class)->latestOfMany();
    }

    public function messages()
    {
        return $this->hasMany(OrderMessage::class)->orderByRaw('occurred_at DESC NULLS LAST')->orderByDesc('id');
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class);
    }

    public function groupDeal()
    {
        return $this->belongsTo(GroupDeal::class);
    }

    /** De open rit waar deze order gratis op meerijdt, zie RouteRun. */
    public function routeRun()
    {
        return $this->belongsTo(RouteRun::class);
    }

    public function groupDealParticipant()
    {
        return $this->hasOne(GroupDealParticipant::class);
    }

    /**
     * Haalt de order op een ander adres op dan waar de klant zit?
     *
     * Leeg betekent "hetzelfde adres", dus de gewone order merkt hier niets van.
     * De postcode telt mee omdat het offerteformulier alleen een vrije regel
     * stuurt en het bestelformulier een volledig adres.
     */
    public function hasSeparatePickupAddress(): bool
    {
        return filled($this->pickup_address) || filled($this->pickup_postcode);
    }

    /**
     * Waar de wagen heen rijdt. Dat is het aparte ophaaladres zodra dat er is en
     * anders gewoon het adres van de klant.
     *
     * Alles wat over het bezoek gaat hoort dit te gebruiken en niet customer_*:
     * de ophaalbon, de planning, de kaart en de mails over het ophalen. De
     * factuur en het certificaat blijven bij customer_*, want die gaan over wie
     * de opdracht gaf.
     *
     * @return array{address: ?string, postcode: ?string, city: ?string}
     */
    public function pickupLocation(): array
    {
        if (! $this->hasSeparatePickupAddress()) {
            return [
                'address'  => $this->customer_address,
                'postcode' => $this->customer_postcode,
                'city'     => $this->customer_city,
            ];
        }

        // Postcode en plaats kunnen leeg zijn terwijl het adres gevuld is: het
        // offerteformulier vraagt één regel vrije tekst. Dan maar terugvallen op
        // die van de klant in plaats van niets te tonen; de vrije regel zelf
        // noemt de plaats meestal ook.
        return [
            'address'  => $this->pickup_address,
            'postcode' => $this->pickup_postcode ?: $this->customer_postcode,
            'city'     => $this->pickup_city ?: $this->customer_city,
        ];
    }

    /** Het ophaaladres op één regel, zonder komma's om niets heen. */
    public function pickupAddressLine(): string
    {
        $at = $this->pickupLocation();

        return trim(trim((string) $at['address']) . ', '
            . trim(trim((string) $at['postcode']) . ' ' . trim((string) $at['city'])), ', ');
    }

    /** Het geplande ophaalmoment als vaste tekst, of null zonder datum. */
    public function pickupMoment(): ?string
    {
        return $this->pickup_date
            ? trim($this->pickup_date->format('Y-m-d').' '.($this->pickup_window ?? ''))
            : null;
    }

    public const RECEIPT_AKKOORD = 'akkoord';

    /**
     * Wat de klant met de knop "Ontvangen" in de ophaalmail liet weten, nu
     * altijd 'akkoord'. Null als hij nog niet klikte, of als hij klikte voor een
     * moment dat inmiddels verzet is.
     */
    public function pickupReceiptAnswer(): ?string
    {
        return $this->pickup_receipt_confirmed_at
            && $this->pickup_receipt_moment !== null
            && $this->pickup_receipt_moment === $this->pickupMoment()
            ? $this->pickup_receipt_answer
            : null;
    }

    public function isQuoteExpired(): bool
    {
        return $this->quote_valid_until && $this->quote_valid_until->isPast();
    }

    /**
     * Wanneer dit een order werd. Bij een geaccepteerde offerte is dat het
     * moment van accepteren, niet created_at: die staat nog op de offertedatum.
     */
    public function orderedAt(): \Carbon\Carbon
    {
        return $this->quote_accepted_at ?? $this->created_at;
    }

    /** Sorteert op orderedAt(), nieuwste eerst. */
    public function scopeLatestOrdered($query)
    {
        return $query->orderByRaw('COALESCE(quote_accepted_at, created_at) DESC')->orderByDesc('id');
    }

    public static function generateOrderNumber(): string
    {
        return \App\Support\NumberSequence::next(config('desnipperaar.order.prefix'), (int) config('desnipperaar.order.start'));
    }

    public function isAbonnement(): bool
    {
        return $this->type === self::TYPE_ABONNEMENT;
    }

    /** Een toegekende kortingscode met een bedrag dat daadwerkelijk iets afhaalt. */
    public function hasCoupon(): bool
    {
        return !empty($this->coupon_code) && (float) $this->coupon_discount > 0;
    }

    /**
     * Er staat een betaalde factuur onder deze order.
     *
     * Dan is de rekening vereffend en ligt de order vast: adres en aantallen
     * wijzigen zou een order veranderen waarvan het geld al binnen is. Wat er dan
     * nog kan is crediteren.
     */
    public function hasPaidInvoice(): bool
    {
        return $this->invoices()
            ->whereNull('credits_invoice_id')
            ->where('status', Invoice::STATUS_PAID)
            ->exists();
    }

    /**
     * De fase waarin deze order verkeert, voor het statuslabel.
     *
     * Betaling en certificaat zeggen meer over waar een order staat dan de
     * toestand zelf: "afgesloten" is waar, maar of het geld binnen is en of de
     * klant zijn certificaat heeft, is wat je wil weten. Die gaan daarom voor.
     *
     * Werkt op de geladen relaties en niet met eigen queries, zodat de orderlijst
     * er niet per regel twee bij krijgt.
     */
    public function stage(): string
    {
        // Geannuleerd gaat voor alles. Er kan een openstaande factuur onder
        // hangen die bij het annuleren is vervallen, en die mag deze order niet
        // alsnog als lopend laten lezen.
        if ($this->isCanceled()) {
            return self::STATE_GEANNULEERD;
        }

        // Is de rekening teruggeboekt, dan zegt dat meer dan betaald of afgesloten:
        // het geld is terug. Alleen als er niets blijft staan, dus elke factuur op
        // deze order heeft zijn creditfactuur. Bij een abonnement met tien perioden
        // is één teruggeboekte maand geen gecrediteerd abonnement.
        //
        // De tegenboeking staat op dezelfde order, dus dit leest mee uit de al
        // geladen relatie en kost geen query.
        $creditnotas  = $this->invoices->filter->isCreditNote();
        $tegengeboekt = $creditnotas->pluck('credits_invoice_id')->all();
        $origineel    = $this->invoices->reject->isCreditNote();

        if ($tegengeboekt && $origineel->isNotEmpty()
            && $origineel->every(fn ($i) => in_array($i->id, $tegengeboekt, true))) {
            // Staat er nog een creditfactuur open, dan moeten wij nog betalen en
            // is de order niet klaar. Pas als ze allemaal zijn teruggeboekt is
            // het geld weg en de order van tafel.
            return $creditnotas->every(fn ($i) => $i->status === Invoice::STATUS_REPAID)
                ? 'repaid'
                : 'credit';
        }

        $betaald = $this->invoices
            ->reject->isCreditNote()
            ->contains(fn ($i) => $i->status === Invoice::STATUS_PAID);

        $certificaat = $this->certificates->isNotEmpty();

        if ($betaald && $certificaat) {
            return 'completed';
        }
        if ($betaald) {
            return 'paid';
        }
        if ($certificaat) {
            return 'certificate';
        }

        // Staat er een datum terwijl de order nog op nieuw staat, dan heeft de
        // klant zelf een moment gekozen en moet er alleen nog een chauffeur bij.
        // In de lijst is dat geen "nieuw" meer: er staat een rit te wachten, en
        // dat is precies wat je in die kolom zoekt.
        if ($this->state === self::STATE_NIEUW && $this->pickup_date) {
            return 'gepland';
        }

        return (string) $this->state;
    }

    /**
     * De omzet op deze order, excl. btw, voor de orderlijst.
     *
     * Telt verstuurde, betaalde en gecrediteerde facturen, met een
     * creditfactuur negatief, dus netto. Staat er alleen nog een concept, dan komt dat bedrag terug met status 'draft', zodat de lijst
     * het als nog niet gefactureerd kan tonen. Zonder factuur valt hij terug op
     * het geoffreerde bedrag, als dat er is, en anders op het bestelde bedrag
     * zoals de orderpagina het uitrekent (na kortingscode).
     *
     * Leest de geladen relatie, geen eigen query.
     *
     * @return array{amount: ?float, status: string}  status: invoiced|draft|quoted|ordered|none
     */
    public function revenue(): array
    {
        $counted = $this->invoices->whereNotIn('status', [Invoice::STATUS_DRAFT, Invoice::STATUS_CANCELED]);
        if ($counted->isNotEmpty()) {
            return ['amount' => round($counted->sum(fn ($i) => (float) $i->amount_excl_btw), 2), 'status' => 'invoiced'];
        }

        $drafts = $this->invoices->where('status', Invoice::STATUS_DRAFT);
        if ($drafts->isNotEmpty()) {
            return ['amount' => round($drafts->sum(fn ($i) => (float) $i->amount_excl_btw), 2), 'status' => 'draft'];
        }

        if ($this->quoted_amount_excl_btw !== null) {
            return ['amount' => (float) $this->quoted_amount_excl_btw, 'status' => 'quoted'];
        }

        $besteld = $this->priceQuote();
        $netto   = round((float) $besteld['subtotal'] - (float) ($besteld['coupon']['amount'] ?? 0), 2);
        if ($netto > 0) {
            return ['amount' => $netto, 'status' => 'ordered'];
        }

        return ['amount' => null, 'status' => 'none'];
    }

    /**
     * Het prijsoverzicht van deze order zoals besteld, met kortingscode: de
     * afgesproken regels van een offerte op maat, anders dozen, containers,
     * datadragers en ophaalkosten.
     */
    public function priceQuote(): array
    {
        if (! empty($this->quote_lines)) {
            $qlines = collect($this->quote_lines)->map(fn ($l) => [
                'label'    => $l['label'] ?? '',
                'qty'      => $l['qty'] ?? 1,
                'unit'     => $l['unit'] ?? 0,
                'subtotal' => $l['subtotal'] ?? 0,
            ])->all();
            $qsub = (float) ($this->quoted_amount_excl_btw ?? array_sum(array_column($qlines, 'subtotal')));

            return $this->applyCoupon([
                'lines'    => $qlines,
                'subtotal' => $qsub,
                'vat'      => round($qsub * 0.21, 2),
                'total'    => round($qsub * 1.21, 2),
            ]);
        }

        return $this->applyCoupon($this->buildPriceQuote($this->box_count, $this->container_count, $this->media_items ?? []));
    }

    /** Het prijsoverzicht voor deze aantallen, tegen de prijzen van deze order. */
    public function buildPriceQuote($boxes, $containers, $media): array
    {
        $q = \App\Support\Pricing::quote((int) $boxes, (int) $containers, (bool) $this->pilot, (bool) $this->first_box_free);
        foreach ((array) $media as $k => $qty) {
            $line = $this->mediaLine($k, (int) $qty);
            if ($line !== null) {
                $q['lines'][] = $line;
            }
        }
        $pickupCost = (float) ($this->pickup_cost ?? 0);
        if ($pickupCost > 0) {
            $q['lines'][] = ['label' => \App\Support\Pricing::soonerPickupLabel($this->pickup_km), 'kind' => 'pickup', 'qty' => 1, 'unit' => $pickupCost, 'subtotal' => $pickupCost];
        }
        if ($this->keepsContainer()) {
            $q['lines'] = array_merge($q['lines'], \App\Support\Pricing::keepLines((int) $containers));
        }
        $q['subtotal'] = round(array_sum(array_column($q['lines'], 'subtotal')), 2);

        // Pricing::quote() rekent subtotal_regular over dozen en containers; de
        // dragers en de ophaalkosten komen er hierboven pas bij. Zonder deze
        // herberekening liet de regel Subtotaal een lager bedrag zien dan de
        // regels erboven, terwijl btw en totaal wel over het volle bedrag gingen.
        $q['subtotal_regular'] = round(array_sum(array_map(
            fn ($l) => $l['was_subtotal'] ?? $l['subtotal'],
            $q['lines']
        )), 2);
        $q['discount'] = round($q['subtotal_regular'] - $q['subtotal'], 2);

        $q['vat']      = round($q['subtotal'] * 0.21, 2);
        $q['total']    = round($q['subtotal'] + $q['vat'], 2);

        return $q;
    }

    /**
     * De kortingscode in het prijsoverzicht, met btw en totaal over het bedrag
     * na korting. Los van buildPriceQuote(), zodat een op maat gemaakte offerte
     * hem ook krijgt in plaats van hem stil te laten vallen.
     */
    public function applyCoupon(array $q): array
    {
        $q['coupon'] = null;
        if (! $this->hasCoupon()) {
            return $q;
        }

        $bedrag = min(round((float) $this->coupon_discount, 2), (float) $q['subtotal']);
        if ($bedrag <= 0) {
            return $q;
        }

        // Via couponLine(), zodat de controle of "25% × € 219,00" ook echt
        // uitkomt op één plek staat.
        $line = \App\Support\Pricing::couponLine(
            $this->coupon_code,
            $bedrag,
            $this->coupon_type,
            $this->coupon_value !== null ? (float) $this->coupon_value : null,
            (float) $q['subtotal'],
        );

        $q['coupon'] = [
            'code'   => $line['code'],
            'amount' => $bedrag,
            'pct'    => $line['pct'] ?? null,
            'base'   => $line['base'] ?? null,
        ];

        $net        = round((float) $q['subtotal'] - $bedrag, 2);
        $q['vat']   = round($net * 0.21, 2);
        $q['total'] = round($net + $q['vat'], 2);

        return $q;
    }

    /**
     * Wat de klant klaarzet, voor een order uit een offerte op maat. Die heeft
     * geen dozen of datadragers ingevuld, alleen de afgesproken regels, dus de
     * ophaalmails vallen daarop terug. Regels over ophalen, spoed of korting zijn
     * geen spullen en blijven weg.
     *
     * @return array<int, array{qty: string, label: string}>
     */
    public function quoteItemsToHaveReady(): array
    {
        if ($this->box_count || $this->container_count || array_filter((array) $this->media_items)) {
            return [];
        }

        $geenSpullen = '/ophaal|ophalen|pickup|pick-up|collect|enl[eè]vement|recogida|transport|spoed|rush|urgent|toeslag|surcharge|korting|discount|remise|descuento|\bkm\b/i';

        return collect($this->quote_lines ?? [])
            ->filter(fn ($l) => trim($l['label'] ?? '') !== '' && (float) ($l['qty'] ?? 0) > 0
                && ! preg_match($geenSpullen, $l['label']))
            ->map(fn ($l) => [
                'qty'   => rtrim(rtrim(number_format((float) $l['qty'], 2, ',', ''), '0'), ','),
                'label' => $l['label'],
            ])
            ->values()
            ->all();
    }

    /**
     * De staffel datadragers waartegen deze order besteld is, als die is
     * vastgezet (quote_locked + price_snapshot.media_tiers). Zo houdt een order
     * van vóór een prijswijziging zijn oude prijs op de orderpagina, de bon en
     * de factuur. Null = de actuele prijzen uit de config.
     */
    public function lockedMediaTiers(): ?array
    {
        $tiers = $this->quote_locked ? ($this->price_snapshot['media_tiers'] ?? null) : null;

        return is_array($tiers) && $tiers !== [] ? $tiers : null;
    }

    /** Pricing::mediaLine() tegen de prijzen van deze order. */
    public function mediaLine(string $key, int $qty): ?array
    {
        $locked = $this->lockedMediaTiers();

        return \App\Support\Pricing::mediaLine(
            $key,
            $qty,
            $locked === null ? null : $locked + \App\Support\Pricing::mediaTiers(),
        );
    }

    /**
     * De prijsopbouw van deze order zoals de orderbevestiging hem noemt, vóór
     * een eventuele kortingscode.
     *
     * Een geaccepteerde offerte rekent met de afgesproken regels, een
     * groepsdeal met de vastgezette snapshot, en de rest wordt opnieuw
     * uitgerekend uit dozen, containers en datadragers.
     */
    public function priceSnapshot(): array
    {
        if (! empty($this->quote_lines)) {
            $lines = collect($this->quote_lines)->map(fn ($l) => [
                'label'    => $l['label'] ?? '',
                'qty'      => $l['qty'] ?? 1,
                'unit'     => $l['unit'] ?? 0,
                'subtotal' => $l['subtotal'] ?? 0,
            ])->all();
            $sub = (float) ($this->quoted_amount_excl_btw ?? array_sum(array_column($lines, 'subtotal')));
            $vat = round($sub * 0.21, 2);

            return [
                'lines'            => $lines,
                'media_lines'      => [],
                'subtotal'         => $sub,
                'subtotal_regular' => $sub,
                'discount'         => 0,
                'vat'              => $vat,
                'total'            => round($sub + $vat, 2),
                'pilot'            => false,
            ];
        }

        return ($this->quote_locked && $this->price_snapshot)
            ? $this->price_snapshot
            : \App\Support\Pricing::snapshot(
                (int) $this->box_count,
                (int) $this->container_count,
                $this->media_items,
                (bool) $this->pilot,
                (bool) $this->first_box_free,
                (float) $this->pickup_cost,
                (float) $this->pickup_rush_fee,
                $this->keepsContainer(),
            );
    }

    /**
     * Het orderbedrag excl. btw, na een kortingscode: wat de klant voor deze
     * order betaalt, los van of er al een factuur is. Dit is de omzet op het
     * dashboard.
     */
    public function amountExclBtw(): float
    {
        $gross = (float) $this->priceSnapshot()['subtotal'];

        if ($this->hasCoupon()) {
            $gross -= min(round((float) $this->coupon_discount, 2), $gross);
        }

        return round(max(0, $gross), 2);
    }

    public function isCanceled(): bool
    {
        return $this->state === self::STATE_GEANNULEERD;
    }

    /**
     * Mag deze order nog van tafel?
     *
     * Twee dingen maken het onomkeerbaar. Is de rit gereden, dan ligt er een
     * getekende bon en is het papier bij ons; dat gebeurde en daar hoort een
     * factuur bij, geen annulering. Is er betaald, dan is de rekening vereffend
     * en hoort het geld via een creditfactuur terug, zodat de tegenboeking in de
     * boeken staat in plaats van dat de order stilletjes verdwijnt.
     *
     * Een abonnement staat er buiten. Dat loopt door en wordt opgezegd, met een
     * einddatum en een retourrit, zie terminateSubscription().
     *
     * Kijkt naar een getekende bon en niet naar de toestand: een bon wordt al
     * aangemaakt zodra er een chauffeur op staat, soms weken voor de rit, en dat
     * mag annuleren niet blokkeren.
     */
    public function canCancel(): bool
    {
        if ($this->isAbonnement() || $this->isCanceled()) {
            return false;
        }

        if ($this->hasPaidInvoice()) {
            return false;
        }

        return ! $this->bons()->whereNotNull('picked_up_at')->exists();
    }

    /** Opgehaald of verder: de rit is gereden en er ligt een bon onder. */
    public function isPickedUp(): bool
    {
        return in_array($this->state, [
            self::STATE_OPGEHAALD,
            self::STATE_VERNIETIGD,
            self::STATE_AFGESLOTEN,
        ], true);
    }

    /**
     * Een korting intrekken kan tot de ophaling.
     *
     * Daarna is de order afgehandeld en heeft de klant het bedrag met korting al
     * gezien, op zijn factuur en in zijn bevestiging. Dat bedrag alsnog omhoog
     * bijstellen is geen correctie maar een prijsverhoging achteraf. Moet er toch
     * iets terug, dan hoort dat via een creditfactuur te lopen.
     */
    public function canWithdrawCoupon(): bool
    {
        return $this->hasCoupon() && ! $this->isPickedUp();
    }

    /** Laat de klant zijn losse rolcontainer(s) langer staan, tegen huur? */
    public function keepsContainer(): bool
    {
        return (bool) $this->container_keep && (int) $this->container_count > 0 && ! $this->isAbonnement();
    }

    /**
     * Het aantal containers waarover huur loopt. Wat de chauffeur op de bon
     * telde gaat voor wat er besteld is, net als bij de orderfactuur.
     */
    public function keptContainerCount(): int
    {
        $bon = $this->bons()->whereNotNull('picked_up_at')->orderBy('picked_up_at')->first();

        return (int) ($bon?->actual_containers ?? $this->container_count);
    }

    /** Staat er nu een container van deze order bij de klant? */
    public function hasContainerOnSite(): bool
    {
        return $this->keepsContainer() && $this->container_keep_since && ! $this->container_collected_on;
    }

    /** Alle ritten onder dit abonnement: bezorging, ophalingen en retour. */
    public function visits()
    {
        return $this->hasMany(Bon::class)->orderBy('planned_for');
    }

    /**
     * Alleen de ophalingen. De bezorgrit hoort er bewust niet bij: die telt niet
     * mee in het ritme, mag niet verdwijnen als de ophaaldag wijzigt, en een
     * herinnering erover moet andere tekst hebben dan "wij halen morgen op".
     */
    public function pickups()
    {
        return $this->hasMany(Bon::class)
            ->where('mode', Bon::MODE_OPHAAL)
            ->orderBy('planned_for');
    }

    /** De rit waarmee de container wordt gebracht. Er is er hooguit één. */
    public function deliveryVisit()
    {
        return $this->hasOne(Bon::class)->where('mode', Bon::MODE_BEZORGING);
    }

    public function retourVisit()
    {
        return $this->hasOne(Bon::class)->where('mode', Bon::MODE_RETOUR);
    }

    /**
     * Aantal dagen tussen twee ophalingen. 2x per week heeft geen vast interval
     * (maandag en donderdag liggen niet even ver uit elkaar) en wordt daarom
     * apart afgehandeld in de generator.
     */
    /** Werkdagen waarop opgehaald kan worden, als ISO-weekdag. */
    const PICKUP_WEEKDAYS = [
        1 => 'maandag',
        2 => 'dinsdag',
        3 => 'woensdag',
        4 => 'donderdag',
        5 => 'vrijdag',
    ];

    /**
     * De vaste ophaaldag. Valt terug op de weekdag van de ingangsdatum, zodat een
     * abonnement zonder expliciete keuze zich gedraagt zoals het altijd al deed.
     */
    public function subPickupWeekday(): ?int
    {
        return $this->sub_pickup_weekday ?? $this->sub_active_from?->dayOfWeekIso;
    }

    public function subPickupWeekdayLabel(): string
    {
        if ($this->sub_freq === '2pw') {
            return 'maandag en donderdag';
        }

        $d = $this->subPickupWeekday();

        return self::PICKUP_WEEKDAYS[$d] ?? '—';
    }

    /** 2x per week ligt vast op maandag en donderdag. */
    const TWICE_WEEKLY_ISO = [1, 4];

    /**
     * De eerste ophaaldatum volgens het ritme, vóór verschuiven voor weekend of
     * feestdag. Staat hier en niet in de planner, omdat de activatiemail dezelfde
     * datum moet noemen als de planner aanmaakt. Twee keer uitrekenen betekent
     * vroeg of laat twee verschillende antwoorden.
     */
    public function subFirstScheduledDate(): ?\Carbon\Carbon
    {
        $delivery = $this->subDeliveryDate();

        if (! $delivery) {
            return null;
        }

        // Eerst brengen, dan pas halen. De eerste ophaling is de bezorgdag plus
        // precies één frequentie, dus bij 1x per 2 weken staat de container er
        // twee weken voordat wij hem voor het eerst legen. Zo heeft de klant een
        // volle cyclus om te vullen. Meteen na het brengen ophalen zou een lege
        // container ophalen zijn.
        //
        // Er zit geen vaste wachttijd in de formule: de bezorgdag is een keuze
        // bij het goedkeuren, de rest volgt eruit.
        if ($this->sub_freq === '2pw') {
            // Twee keer per week vult snel; de eerstvolgende vaste dag na de
            // bezorging is genoeg wachttijd.
            $cursor = $delivery->copy()->addDay();
            while (! in_array($cursor->dayOfWeekIso, self::TWICE_WEEKLY_ISO, true)) {
                $cursor->addDay();
            }

            return $cursor;
        }

        $interval = $this->subIntervalDays();
        if (! $interval) {
            return null;
        }

        $cursor = $delivery->copy()->addDays($interval);

        // De bezorgdag ligt al op de afgesproken weekdag en elk interval is een
        // veelvoud van zeven, dus dit klopt meestal meteen. De lus is er voor
        // oudere rijen waar dat niet zo is.
        $weekday = $this->subPickupWeekday() ?? $cursor->dayOfWeekIso;
        while ($cursor->dayOfWeekIso !== $weekday) {
            $cursor->addDay();
        }

        return $cursor;
    }

    /**
     * De dag waarop wij de container brengen. Dat is ook de dag waarop het
     * contract en de facturatie beginnen: vanaf dat moment staat de container
     * bij de klant. sub_active_from is die datum, deze methode is er om dat in
     * de code leesbaar te houden.
     */
    public function subDeliveryDate(): ?\Carbon\Carbon
    {
        return $this->sub_active_from?->copy()->startOfDay();
    }

    /**
     * De eerstvolgende ophaaldatum. Is er al een ophaling ingepland, dan die,
     * want dat is wat de klant en de chauffeur zien staan. Anders de berekende
     * eerste datum, verschoven als hij op een weekend of feestdag valt.
     */
    public function nextPickupDate(): ?\Carbon\Carbon
    {
        $planned = $this->pickups()
            ->whereDate('planned_for', '>=', now()->toDateString())
            ->orderBy('planned_for')
            ->first();

        if ($planned) {
            return $planned->planned_for;
        }

        $slot = $this->subFirstScheduledDate();

        // Dezelfde verschuifregel als de planner, anders noemt de mail een datum
        // waarop geen rit wordt aangemaakt.
        return $slot ? \App\Support\WorkingDays::nextSameWeekday($slot) : null;
    }

    public function subIntervalDays(): ?int
    {
        return match ($this->sub_freq) {
            '4w' => 28,
            '2w' => 14,
            '1w' => 7,
            default => null,
        };
    }

    public function subTermLabel(): string
    {
        return self::SUB_TERM_LABELS[$this->sub_term] ?? ($this->sub_term ?: '—');
    }

    /** Korte naam van de looptijd, voor op de factuur: Flex, Vast, Jaarbetaling. */
    public function subTermShort(): string
    {
        return [
            'flex' => 'Flex',
            'vast' => 'Vast',
            'jaar' => 'Jaarbetaling',
            self::SUB_TERM_MONTHLY => 'Maandelijks',
        ][$this->sub_term] ?? ucfirst((string) $this->sub_term);
    }

    public function subFreqLabel(): string
    {
        return self::SUB_FREQS[$this->sub_freq] ?? ($this->sub_freq ?: '—');
    }

    /**
     * Afgeleide status van een abonnement, net zoals de offertelijst dat doet.
     * Er is bewust geen statuskolom: elke stap heeft al een eigen timestamp, en
     * twee bronnen van waarheid lopen vroeg of laat uit elkaar.
     */
    public function subStatus(): string
    {
        if ($this->hasEnded())        return 'beeindigd';
        if ($this->sub_terminated_at) return 'opgezegd';
        if ($this->sub_active_from)   return 'actief';
        if ($this->quote_accepted_at) return 'geaccepteerd';
        if ($this->quote_sent_at)     return $this->isQuoteExpired() ? 'verlopen' : 'verzonden';

        return 'te beantwoorden';
    }

    /**
     * Mag dit abonnement terug naar "aanvraag"?
     *
     * Alleen zolang er niets onomkeerbaars is gebeurd. Is er al een ophaling
     * gereden (die heeft een bon) of is er al een factuur uit, dan zou
     * terugzetten administratie wissen die ergens anders al is gebruikt. Dan is
     * opzeggen de juiste weg, niet doen alsof het nooit heeft gelopen.
     */
    public function canResetToPending(): bool
    {
        if (! $this->isAbonnement() || ! $this->sub_active_from) {
            return false;
        }

        if ($this->invoices()->whereNotNull('period_start')->exists()) {
            return false;
        }

        // Kijken naar een GETEKENDE bon, niet naar het bestaan van een bon. Een
        // bon wordt al aangemaakt zodra er een chauffeur wordt toegewezen, soms
        // weken voor de rit. Dat blokkeerde het terugzetten van een abonnement
        // waar nog niets voor was gereden.
        //
        // picked_up_at is hetzelfde signaal dat CertificateController gebruikt om
        // te bepalen of er echt iets is gebeurd. Ook de bezorgrit telt mee: is
        // die getekend, dan staat de container bij de klant en is "nooit
        // geactiveerd" niet meer waar.
        return ! $this->bons()->whereNotNull('picked_up_at')->exists();
    }

    /** Opgezegd én de einddatum is voorbij. Tot dan loopt het abonnement door. */
    public function hasEnded(): bool
    {
        return $this->sub_ends_on !== null && $this->sub_ends_on->isPast();
    }

    /** Loopt nu, ongeacht of er al is opgezegd. Bepaalt of we nog factureren. */
    public function isRunning(): bool
    {
        return $this->isAbonnement() && $this->sub_active_from !== null && ! $this->hasEnded();
    }

    /**
     * Minimale looptijd in maanden, zoals gepubliceerd op /rolcontainer-huren.
     * Flex is drie maanden, Vast en Jaarbetaling twaalf. Na die termijn loopt
     * alles maandelijks door en mag er op elk moment worden opgezegd.
     */
    public function subMinimumMonths(): int
    {
        return match ($this->sub_term) {
            'flex' => 3,
            self::SUB_TERM_MONTHLY => 0,
            default => 12,
        };
    }

    /**
     * Laatste dag van de minimumtermijn.
     *
     * Rekenen vanaf de 1e van de startmaand, met NoOverflow. addMonths() op een
     * 31e schuift door naar de volgende maand (31 januari plus drie maanden is
     * 1 mei, niet 30 april), en dat zou een klant die op een maandeinde start
     * een hele maand langer vastzetten.
     */
    public function minimumTermEnd(): ?\Carbon\Carbon
    {
        $anchor = $this->subTermAnchor();

        if (! $anchor) {
            return null;
        }

        return $anchor->copy()
            ->startOfMonth()
            ->addMonthsNoOverflow($this->subMinimumMonths())
            ->endOfMonth()
            ->startOfDay();
    }

    /**
     * Startpunt van de lopende termijn. Bij een verlenging schuift dit door, dus
     * hiervandaan rekenen en niet vanaf sub_active_from. Oudere rijen hebben nog
     * geen anker en vallen terug op de activatiedatum.
     */
    public function subTermAnchor(): ?\Carbon\Carbon
    {
        return $this->sub_term_started_on ?? $this->sub_active_from;
    }


    /**
     * Einde van de factuurperiode die op $start begint.
     *
     * De prijs is per 4 weken, niet per kalendermaand: zo adverteren wij het en
     * zo is de prijs gezet. Een periode is dus precies 28 dagen (52 weken bij
     * jaarbetaling), geteld vanaf de bezorgdag. Geen maandgrenzen, en daardoor
     * geen deelperiode aan het begin: de eerste periode start op de bezorgdag en
     * loopt vol.
     */
    public function subPeriodEnd(\Carbon\Carbon $start): \Carbon\Carbon
    {
        // Jaarbetaling is één factuur voor het hele contractjaar, dus de periode
        // loopt tot het einde van de termijn en niet tot 52 weken. Die twee
        // schelen elf dagen: met 52 weken zou er vlak voor het termijneinde nog
        // een tweede jaarfactuur uitgaan.
        if ($this->sub_term === 'jaar') {
            return $start->copy()->startOfMonth()->addMonthsNoOverflow(12)->endOfMonth()->startOfDay();
        }

        return $start->copy()->addWeeks(4)->subDay()->startOfDay();
    }

    /**
     * Lengte van een volle periode in dagen. De noemer voor een deelperiode.
     * Die deelperiode ontstaat alleen nog bij opzeggen midden in een periode,
     * niet meer aan het begin, want de periode begint op de bezorgdag.
     */
    public function subPeriodNominalDays(\Carbon\Carbon $start): int
    {
        // Uit subPeriodEnd afleiden, niet zelf narekenen: bij jaarbetaling is een
        // periode het contractjaar en niet 52 weken.
        return $start->copy()->startOfDay()->diffInDays($this->subPeriodEnd($start)) + 1;
    }

    /**
     * Datum waarop de lopende contracttermijn afloopt. Alleen Vast en Jaar
     * hebben er een. Flex en de losse maandtermijn lopen gewoon door, daar valt
     * niets te verlengen.
     */
    public function subRenewalDate(): ?\Carbon\Carbon
    {
        return in_array($this->sub_term, ['vast', 'jaar'], true) ? $this->minimumTermEnd() : null;
    }

    /**
     * Zet een afgelopen Vast of Jaar om naar de losse maandtermijn, tegen het
     * maandtarief van Vast. Dat is wat de site belooft na twaalf maanden, en het
     * is ook de eerlijke prijs: de klant heeft die twaalf maanden gedraaid.
     * Terugzetten naar 'vast' zou hem stilzwijgend een nieuwe termijn in duwen.
     */
    /**
     * Reageert de klant niet op de verlengmail, dan gaat het abonnement over naar
     * Flex. Vast en Jaar zijn de voordeeltarieven met een looptijd; wie zijn
     * termijn niet verlengt valt terug op het losse Flex-tarief.
     *
     * De ankerdatums (sub_active_from, sub_term_started_on) blijven staan. De
     * klant heeft zijn termijn van twaalf maanden al vervuld, dus er geldt geen
     * nieuwe minimumtermijn en geen retourkosten: Flex loopt hier maand tot maand
     * en is altijd opzegbaar, zoals de site belooft. Omdat sub_active_from ouder
     * is dan twaalf maanden, valt owesReturnCost hier vanzelf weg.
     */
    public function convertToFlex(): void
    {
        $this->update([
            'sub_term'                => 'flex',
            'sub_price_excl_btw'      => config("desnipperaar.subscription.prices.flex.{$this->sub_freq}")
                                          ?? $this->sub_price_excl_btw,
            'sub_renewal_notified_at' => null,
        ]);
    }

    /**
     * De vroegste datum waarop dit abonnement mag stoppen.
     *
     * Facturatie loopt per kalendermaand, dus een opzegging landt altijd op de
     * laatste dag van een maand. Twee grenzen tellen, en de laatste wint: de
     * lopende maand moet af, en de minimumtermijn moet voorbij zijn. Er is geen
     * opzegtermijn, want die staat nergens op de site en dan mogen we hem ook
     * niet rekenen.
     */
    public function earliestTerminationDate(?\Carbon\Carbon $on = null): \Carbon\Carbon
    {
        $on = $on ? $on->copy() : now();

        $endOfThisMonth = $on->copy()->endOfMonth()->startOfDay();
        $minimumTermEnd = $this->minimumTermEnd();

        if (! $minimumTermEnd) {
            return $endOfThisMonth;
        }

        return $minimumTermEnd->greaterThan($endOfThisMonth) ? $minimumTermEnd : $endOfThisMonth;
    }

    /**
     * € 75 logistieke retourkosten, alleen bij Flex dat binnen twaalf maanden
     * stopt. Gepubliceerd als "geen boete, alleen de werkelijke rit", dus het
     * hoort als eigen regel op de slotfactuur te staan, niet verstopt in het
     * maandbedrag.
     */
    public function owesReturnCost(): bool
    {
        if ($this->sub_term !== 'flex' || ! $this->sub_active_from || ! $this->sub_ends_on) {
            return false;
        }

        return $this->sub_ends_on->lessThan($this->sub_active_from->copy()->addMonthsNoOverflow(12));
    }

    public static function generateSubscriptionReference(): string
    {
        return \App\Support\NumberSequence::next(config('desnipperaar.order.sub_prefix'), (int) config('desnipperaar.order.start'));
    }

    public static function generateQuoteReference(): string
    {
        return \App\Support\NumberSequence::next(config('desnipperaar.order.quote_prefix'), (int) config('desnipperaar.order.start'));
    }
}
