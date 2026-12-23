<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    use HasFactory;

    const STATUS_DRAFT    = 'draft';
    const STATUS_SENT     = 'sent';
    const STATUS_PAID     = 'paid';
    const STATUS_CANCELED = 'canceled';

    // Een creditfactuur loopt de gewone reis niet: hij wordt niet betaald en kan
    // dus niet vervallen. Met 'sent' kreeg hij een dag later OVERDUE in het rood,
    // terwijl er niets te innen valt. Deze status draagt hij vanaf het aanmaken,
    // versturen verandert daar niets aan.
    const STATUS_CREDIT   = 'credit';

    // En hier is het geld daadwerkelijk teruggeboekt. Het verschil met 'credit'
    // is precies wat je in de lijst wil zien: bij credit staat er nog een bedrag
    // open naar de klant toe, bij repaid is de order echt van tafel.
    const STATUS_REPAID   = 'repaid';

    protected $fillable = [
        'invoice_number', 'order_id', 'bon_id', 'period_start', 'period_end',
        'credits_invoice_id', 'credit_reason',
        'customer_name', 'customer_company', 'customer_email',
        'customer_address', 'customer_postcode', 'customer_city', 'customer_reference',
        'lines',
        'amount_excl_btw', 'vat_rate', 'vat_amount', 'amount_incl_btw',
        'issued_at', 'due_at', 'sent_at', 'paid_at', 'reminders',
        'status', 'pdf_path',
    ];

    protected $casts = [
        'lines'           => 'array',
        'amount_excl_btw' => 'decimal:2',
        'vat_rate'        => 'decimal:3',
        'vat_amount'      => 'decimal:2',
        'amount_incl_btw' => 'decimal:2',
        'issued_at'       => 'date',
        'due_at'          => 'date',
        'period_start'    => 'date',
        'period_end'      => 'date',
        'sent_at'         => 'datetime',
        'paid_at'         => 'datetime',
        'reminders'       => 'array',
    ];

    /**
     * Zet de kortingsregel van de order op deze factuur en herberekent de bedragen.
     *
     * Idempotent: een bestaande kortingsregel gaat er eerst af, zodat opnieuw
     * toekennen of intrekken niet stapelt. De korting wordt afgetopt op het
     * factuurbedrag, want een negatieve factuur is geen korting maar een
     * creditfactuur, en die loopt via createCreditNote().
     *
     * Roept bewust geen enkele statuswijziging aan: of een al verstuurde factuur
     * herrekend mag worden is een besluit van de aanroeper, niet van dit model.
     */
    public function syncCouponLine(): self
    {
        $lines = array_values(array_filter(
            $this->lines ?? [],
            fn ($l) => !\App\Support\Pricing::isCouponLine($l)
        ));

        $coupon = self::couponLineFor($lines, $this->order);
        if ($coupon !== null) {
            $lines[] = $coupon;
        }

        $subtotal = round(array_sum(array_column($lines, 'subtotal')), 2);
        $vat      = round($subtotal * (float) $this->vat_rate, 2);

        $this->update([
            'lines'           => $lines,
            'amount_excl_btw' => $subtotal,
            'vat_amount'      => $vat,
            'amount_incl_btw' => round($subtotal + $vat, 2),
        ]);

        return $this;
    }

    /**
     * De kortingsregel die de kortingscode van de order oplevert op deze regels,
     * of null als er geen korting is.
     *
     * Eén plek voor de som, want de bon rekent hem ook uit. Toont de bon een
     * ander bedrag dan straks op de factuur staat, dan tekent de klant niet.
     */
    public static function couponLineFor(array $lines, ?Order $order): ?array
    {
        $lines = array_filter($lines, fn ($l) => !\App\Support\Pricing::isCouponLine($l));

        // Twee bedragen, en ze zijn niet hetzelfde. Het factuurbedrag is de
        // bovengrens van wat een korting kan wegnemen, want meer terugbrengen dan
        // er staat kan niet. De grondslag van het percentage is smaller en laat de
        // ophaalregels erbuiten, zie grossExclBtw().
        $factuurbedrag = round(array_sum(array_column($lines, 'subtotal')), 2);
        $grondslag     = round(array_sum(array_map(
            fn ($l) => (\App\Support\Pricing::isPickupLine($l) || \App\Support\Pricing::isKeepLine($l)) ? 0 : $l['subtotal'],
            $lines
        )), 2);

        $discount = min(round((float) ($order?->coupon_discount ?? 0), 2), $factuurbedrag);

        if (! $order || empty($order->coupon_code) || $discount <= 0) {
            return null;
        }

        // De grondslag is het bedrag van deze factuur, niet wat er bij het
        // toekennen op de order stond: de klant moet de som kunnen nalopen
        // met de regels die hij voor zich heeft.
        return \App\Support\Pricing::couponLine(
            $order->coupon_code,
            $discount,
            $order->coupon_type,
            $order->coupon_value !== null ? (float) $order->coupon_value : null,
            $grondslag,
        );
    }

    /**
     * De grondslag voor een kortingscode op deze factuur.
     *
     * Zonder de kortingsregel zelf, want daar wordt de korting op gerekend, en
     * zonder de ophaalregels. Die rit is doorbelaste kilometers; het
     * winkelwagentje op /order houdt hem ook buiten de grondslag en zet hem er
     * pas na de korting bovenop. Zou de factuur er hier wel overheen rekenen, dan
     * kreeg wie zijn code vergat en hem hier met de hand kreeg toegekend meer
     * korting dan wie hem meteen invulde.
     */
    public function grossExclBtw(): float
    {
        return round(array_sum(array_map(
            fn ($l) => (\App\Support\Pricing::isCouponLine($l) || \App\Support\Pricing::isPickupLine($l) || \App\Support\Pricing::isKeepLine($l))
                ? 0
                : $l['subtotal'],
            $this->lines ?? []
        )), 2);
    }

    public function order()  { return $this->belongsTo(Order::class); }
    public function bon()    { return $this->belongsTo(Bon::class); }

    /** De factuur die dit stuk tegenboekt. Gevuld = dit IS een creditfactuur. */
    public function creditsInvoice() { return $this->belongsTo(self::class, 'credits_invoice_id'); }

    /** De creditfactuur die dit stuk tegenboekt, als die er is. */
    public function creditNote()     { return $this->hasOne(self::class, 'credits_invoice_id'); }

    public function isCreditNote(): bool
    {
        return $this->credits_invoice_id !== null;
    }

    /** Afgeleid uit het bestaan van een tegenboeking, geen aparte statuskolom. */
    public function isCredited(): bool
    {
        return $this->creditNote()->exists();
    }

    /**
     * Boek deze factuur tegen met een creditfactuur.
     *
     * Het origineel blijft ongemoeid: de klant heeft hem al en een verstuurd
     * stuk hoort in de boekhouding te blijven staan. De creditfactuur draait de
     * regels en bedragen om, zodat het saldo op nul komt.
     */
    public function createCreditNote(?string $reason = null): self
    {
        $lines = array_map(function ($line) {
            $line['unit']     = -abs((float) ($line['unit'] ?? 0));
            $line['subtotal'] = -abs((float) ($line['subtotal'] ?? 0));
            return $line;
        }, (array) $this->lines);

        return self::create([
            'invoice_number'     => self::generateInvoiceNumber(),
            'credits_invoice_id' => $this->id,
            'credit_reason'      => $reason,
            'order_id'           => $this->order_id,
            'bon_id'             => $this->bon_id,
            'period_start'       => null,   // een creditfactuur claimt geen periode:
            'period_end'         => null,   // de unique index blijft zo vrij voor een herfacturatie
            'customer_name'      => $this->customer_name,
            'customer_company'   => $this->customer_company,
            'customer_email'     => $this->customer_email,
            'customer_address'   => $this->customer_address,
            'customer_postcode'  => $this->customer_postcode,
            'customer_city'      => $this->customer_city,
            'customer_reference' => $this->customer_reference,
            'lines'              => $lines,
            'amount_excl_btw'    => -abs((float) $this->amount_excl_btw),
            'vat_rate'           => $this->vat_rate,
            'vat_amount'         => -abs((float) $this->vat_amount),
            'amount_incl_btw'    => -abs((float) $this->amount_incl_btw),
            'issued_at'          => now()->toDateString(),
            'due_at'             => now()->toDateString(),
            'status'             => self::STATUS_CREDIT,
        ]);
    }

    public static function generateInvoiceNumber(): string
    {
        return \App\Support\NumberSequence::next(
            config('desnipperaar.invoice.prefix'),
            (int) config('desnipperaar.invoice.start'),
        );
    }

    /**
     * Bouw de factuur voor één abonnementsperiode, vooruit.
     *
     * Bewust los van fromBon(). Die herrekent alles uit de losse doos- en
     * containerprijzen via Pricing::quote() en negeert wat er is afgesproken.
     * Voor een abonnement is de afgesproken prijs (sub_price_excl_btw) juist het
     * enige dat telt, dus dit pad rekent niets opnieuw uit.
     *
     * Dit is ook het aanknopingspunt voor automatische incasso later: bedrag en
     * periode worden hier bepaald, het versturen en innen gebeurt erbuiten.
     */
    public static function fromSubscription(Order $order, \Carbon\Carbon $periodStart): self
    {
        $customer = $order->customer;
        $isYear   = $order->sub_term === 'jaar';

        $periodStart = $periodStart->copy()->startOfDay();
        $periodEnd   = $order->subPeriodEnd($periodStart);

        // Een opgezegd abonnement stopt midden in een periode. Verder factureren
        // dan de einddatum zou de klant laten betalen voor een container die al
        // is opgehaald.
        if ($order->sub_ends_on && $order->sub_ends_on->lessThan($periodEnd)) {
            $periodEnd = $order->sub_ends_on->copy()->startOfDay();
        }

        $price = (float) $order->sub_price_excl_btw;

        // Een gedeeltelijke periode rekenen we naar rato van de dagen. Bij een
        // maand is de noemer de lengte van die maand, niet de lengte van het
        // stuk dat we factureren: een start op de 15e is 17 van 31 dagen, geen
        // volle maand. Bij jaarbetaling is de noemer het hele jaar, zodat een
        // staartperiode na opzeggen nooit een vol jaar in rekening brengt.
        $daysInPeriod = $periodStart->diffInDays($periodEnd) + 1;
        $daysInFull   = $order->subPeriodNominalDays($periodStart);

        $amount = $daysInPeriod < $daysInFull
            ? round($price * $daysInPeriod / $daysInFull, 2)
            : $price;

        $label = sprintf(
            'Abonnement archiefvernietiging 240 L · %s · %s (%s t/m %s)',
            $order->subTermShort(),
            $order->subFreqLabel(),
            $periodStart->format('d-m-Y'),
            $periodEnd->format('d-m-Y'),
        );
        if ($amount !== $price) {
            $label .= sprintf(', naar rato %d van %d dagen', $daysInPeriod, $daysInFull);
        }

        $lines = [[
            'label'    => $label,
            'qty'      => 1,
            'unit'     => $amount,
            'subtotal' => $amount,
        ]];

        // Slotfactuur van een Flex dat binnen twaalf maanden stopt: de retourrit
        // erbij, als eigen zichtbare regel.
        $isFinal = $order->sub_ends_on && $periodEnd->equalTo($order->sub_ends_on);
        if ($isFinal && $order->owesReturnCost()) {
            $cost = (float) config('desnipperaar.subscription.return_cost');
            $lines[] = [
                'label'    => 'Logistieke retourkosten container (opzegging binnen 12 maanden)',
                'qty'      => 1,
                'unit'     => $cost,
                'subtotal' => $cost,
            ];
        }

        $subtotal = round(array_sum(array_column($lines, 'subtotal')), 2);
        $vat      = round($subtotal * 0.21, 2);
        $total    = round($subtotal + $vat, 2);

        return self::create([
            'invoice_number'    => self::generateInvoiceNumber(),
            'order_id'          => $order->id,
            'bon_id'            => null,
            'period_start'      => $periodStart->toDateString(),
            'period_end'        => $periodEnd->toDateString(),
            'customer_name'     => $order->customer_name,
            'customer_company'  => $customer?->company,
            'customer_email'    => $order->customer_email,
            'customer_address'  => $order->customer_address,
            'customer_postcode' => $order->customer_postcode,
            'customer_city'     => $order->customer_city,
            'lines'             => $lines,
            'amount_excl_btw'   => $subtotal,
            'vat_rate'          => 0.21,
            'vat_amount'        => $vat,
            'amount_incl_btw'   => $total,
            'issued_at'         => now()->toDateString(),
            'due_at'            => now()->addDays(config('desnipperaar.invoice.payment_terms_days'))->toDateString(),
            'status'            => self::STATUS_DRAFT,
        ]);
    }

    /**
     * De huurfactuur voor één maand van een container die bij de klant staat.
     *
     * De eerste maand staat op de orderfactuur (fromBon), dus dit pad begint bij
     * maand twee. Geen herrekening uit de orderprijzen en geen kortingscode: het
     * is een vast bedrag per container per maand. De unique index op
     * (order_id, period_start) houdt een tweede factuur voor dezelfde maand tegen.
     */
    public static function fromContainerRent(Order $order, \Carbon\Carbon $periodStart, \Carbon\Carbon $periodEnd): self
    {
        $customer    = $order->customer;
        $periodStart = $periodStart->copy()->startOfDay();
        $periodEnd   = $periodEnd->copy()->startOfDay();
        $count       = $order->keptContainerCount();
        $rent        = \App\Support\Pricing::keepRentMonth();

        $lines = [[
            'label'    => \App\Support\Pricing::KEEP_MONTH_LABEL,
            'kind'     => 'keep',
            // Taalneutraal, zodat elke factuurtaal hem onder het label kan zetten.
            'period'   => $periodStart->format('d-m-Y').' – '.$periodEnd->format('d-m-Y'),
            'qty'      => $count,
            'unit'     => $rent,
            'subtotal' => round($rent * $count, 2),
        ]];

        $subtotal = round(array_sum(array_column($lines, 'subtotal')), 2);
        $vat      = round($subtotal * 0.21, 2);
        $total    = round($subtotal + $vat, 2);

        return self::create([
            'invoice_number'    => self::generateInvoiceNumber(),
            'order_id'          => $order->id,
            'bon_id'            => null,
            'period_start'      => $periodStart->toDateString(),
            'period_end'        => $periodEnd->toDateString(),
            'customer_name'     => $order->customer_name,
            'customer_company'  => $customer?->company,
            'customer_email'    => $order->customer_email,
            'customer_address'  => $order->customer_address,
            'customer_postcode' => $order->customer_postcode,
            'customer_city'     => $order->customer_city,
            'lines'             => $lines,
            'amount_excl_btw'   => $subtotal,
            'vat_rate'          => 0.21,
            'vat_amount'        => $vat,
            'amount_incl_btw'   => $total,
            'issued_at'         => now()->toDateString(),
            'due_at'            => now()->addDays(config('desnipperaar.invoice.payment_terms_days'))->toDateString(),
            'status'            => self::STATUS_DRAFT,
        ]);
    }

    /** Build an invoice from a signed bon — sole entry point. */
    public static function fromBon(Bon $bon): self
    {
        $order    = $bon->order;
        $customer = $order->customer;

        // Een ophaling onder een abonnement mag hier nooit langs. Deze methode
        // herrekent uit de losse doos- en containerprijzen, dus dat zou een
        // rekening van ruim honderd euro opleveren bovenop het maandbedrag dat
        // de klant al betaalt. De abonnementsfactuur loopt via fromSubscription().
        if ($order->isAbonnement()) {
            throw new \LogicException(
                "Order {$order->order_number} is een abonnement en wordt per periode "
                . 'gefactureerd via fromSubscription(), niet per rit.'
            );
        }

        $boxes      = $bon->actual_boxes      ?? $order->box_count;
        $containers = $bon->actual_containers ?? $order->container_count;
        $media      = !empty($bon->actual_media) ? $bon->actual_media : ($order->media_items ?? []);

        $quote = \App\Support\Pricing::quote(
            (int) $boxes,
            (int) $containers,
            (bool) $order->pilot,
            (bool) $order->first_box_free,
        );

        $lines = $quote['lines'];

        // Een geaccepteerde offerte op maat heeft geen dozen of datadragers, alleen
        // de afgesproken regels. Zonder deze tak kwam daar een lege factuur van
        // nul euro uit. De offerte is de prijs, dus geen herberekening uit de bon.
        $fromQuote = ! empty($order->quote_lines);
        if ($fromQuote) {
            $lines = $order->priceSnapshot()['lines'];
            $media = [];
        }

        // Add media lines.
        // Richer invoice labels; pricing + staffel come from the central Pricing class.
        $mediaLabels = \App\Support\Pricing::MEDIA_LABELS_INVOICE;
        foreach ($media as $k => $q) {
            $line = $order->mediaLine($k, (int) $q);
            if ($line !== null) {
                $line['label'] = $mediaLabels[$k] ?? $line['label'];
                $lines[] = $line;
            }
        }

        // Pickup surcharge for the "sooner" option (0 for free pickup / regio Amsterdam).
        $pickupCost = (float) ($order->pickup_cost ?? 0);
        if ($pickupCost > 0 && ! $fromQuote) {
            $lines[] = [
                'label'    => \App\Support\Pricing::soonerPickupLabel($order->pickup_km),
                'kind'     => 'pickup',
                'qty'      => 1,
                'unit'     => $pickupCost,
                'subtotal' => $pickupCost,
            ];
        }

        // Spoedtoeslag: aparte regel, want dit is een latere keuze van de klant
        // op de planpagina en geen onderdeel van de prijs uit de bevestiging.
        $rushFee = (float) ($order->pickup_rush_fee ?? 0);
        if ($rushFee > 0) {
            $lines[] = [
                'label'    => 'Spoedtoeslag ophalen',
                'kind'     => 'pickup',
                'qty'      => 1,
                'unit'     => $rushFee,
                'subtotal' => $rushFee,
            ];
        }

        // Container die blijft staan: extra rit en de eerste maand huur. De
        // volgende maanden komen via fromContainerRent().
        if ($order->keepsContainer()) {
            $lines = array_merge($lines, \App\Support\Pricing::keepLines((int) $containers));
        }

        $subtotal = array_sum(array_column($lines, 'subtotal'));
        $vat      = round($subtotal * 0.21, 2);
        $total    = round($subtotal + $vat, 2);

        $invoice = self::create([
            'invoice_number'    => self::generateInvoiceNumber(),
            'order_id'          => $order->id,
            'bon_id'            => $bon->id,
            'customer_name'     => $order->customer_name,
            'customer_company'  => $customer?->company,
            'customer_email'    => $order->customer_email,
            'customer_address'  => $order->customer_address,
            'customer_postcode' => $order->customer_postcode,
            'customer_city'     => $order->customer_city,
            'lines'             => $lines,
            'amount_excl_btw'   => $subtotal,
            'vat_rate'          => 0.21,
            'vat_amount'        => $vat,
            'amount_incl_btw'   => $total,
            'issued_at'         => now()->toDateString(),
            'due_at'            => now()->addDays(config('desnipperaar.invoice.payment_terms_days'))->toDateString(),
            'status'            => self::STATUS_DRAFT,
        ]);

        // Een kortingscode die al op de order staat hoort meteen op de eerste
        // factuur, niet pas als iemand hem daar later nog eens op zet.
        $invoice->setRelation('order', $order);

        return $invoice->syncCouponLine();
    }
}
