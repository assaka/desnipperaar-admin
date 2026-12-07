<?php

namespace App\Http\Controllers;

use App\Mail\OrderCreated;
use App\Mail\PickupConfirmed;
use App\Mail\QuoteRequested;
use App\Mail\QuoteSent;
use App\Mail\QuoteValidityUpdated;
use App\Mail\ReviewRequested;
use App\Mail\SubscriptionActivated;
use App\Mail\SubscriptionPickupDayChanged;
use App\Mail\SubscriptionTerminated;
use App\Models\Bon;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderMessage;
use App\Support\WhatsApp;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function index()
    {
        // invoices en certificates erbij voor het statuslabel: dat kijkt of er is
        // betaald en of er een certificaat is. Zonder dit haalt de lijst er per
        // regel twee queries bij.
        $orders = Order::with(['customer', 'invoices', 'certificates'])
            ->where('type', Order::TYPE_DIRECT)
            ->latestOrdered()
            ->paginate(25);
        return view('orders.index', compact('orders'));
    }

    public function offertes()
    {
        $offertes = Order::with('customer')
            ->where('type', Order::TYPE_QUOTE)
            ->orderByDesc('id')
            ->paginate(25);
        return view('offertes.index', compact('offertes'));
    }

    /**
     * Abonnementen staan los van /orders en /offertes. Ze blijven hier ook
     * staan nadat de klant heeft geaccepteerd: een abonnement loopt door, en
     * verdwijnt dus niet uit de lijst zoals een geaccepteerde offerte dat doet.
     */
    public function abonnementen()
    {
        $abonnementen = Order::with('customer')
            ->where('type', Order::TYPE_ABONNEMENT)
            ->latestOrdered()
            ->paginate(25);
        return view('abonnementen.index', compact('abonnementen'));
    }

    /**
     * Detailpagina van een abonnement. Bewust een eigen view en niet orders.show:
     * die pagina gaat uit van één klus met een prijs per doos, een ophaaldatum en
     * een bon, en stond vol met uitzonderingen om te verbergen wat voor een
     * contract niet klopt.
     */
    public function showAbonnement(Order $order)
    {
        abort_unless($order->isAbonnement(), 404);

        $order->load('customer', 'invoices');

        return view('abonnementen.show', compact('order'));
    }

    /**
     * Keur een abonnementsaanvraag goed en zet hem live.
     *
     * Bewust geen offerte-met-acceptatie zoals bij maatwerk. De prijs staat al
     * vast bij de aanvraag (die komt uit de gepubliceerde tabel), dus er valt
     * niets te offreren en niets te accepteren. Het is een aanvraag die wacht op
     * goedkeuring, meer niet.
     *
     * De ingangsdatum is de eerste ophaaldatum. Daar begint de looptijd en daar
     * begint de facturatie, met de eerste maand naar rato.
     */
    public function activateSubscription(Request $request, Order $order)
    {
        abort_unless($order->isAbonnement(), 422, 'Only subscriptions can be activated.');
        abort_if($order->sub_active_from !== null, 422, 'This subscription is already active.');

        $data = $request->validate([
            'starts_on'      => 'required|date',
            'pickup_weekday' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(Order::PICKUP_WEEKDAYS))],
        ], [
            'starts_on.required' => 'Kies de ingangsdatum.',
        ]);

        $notBefore = \Carbon\Carbon::parse($data['starts_on'])->startOfDay();
        $weekday   = (int) ($data['pickup_weekday'] ?? min($notBefore->dayOfWeekIso, 5));

        // De opgegeven datum is de bezorgdag: de dag dat wij de container komen
        // brengen. Daar begint het contract en daar begint de facturatie, want
        // vanaf dat moment staat de container bij de klant. De eerste ophaling
        // volgt een cyclus later, zie Order::subFirstScheduledDate().
        //
        // Dit is bewust de ritmedatum en niet de eventueel verschoven dag. Valt
        // die op een feestdag, dan schuift die rit een week op, maar het
        // ritme blijft staan. Zou het contract op de verschoven dag beginnen,
        // dan zou de planner een cyclus overslaan.
        $startsOn = $notBefore->copy();
        if ($order->sub_freq === '2pw') {
            while (! in_array($startsOn->dayOfWeekIso, Order::TWICE_WEEKLY_ISO, true)) {
                $startsOn->addDay();
            }
        } else {
            while ($startsOn->dayOfWeekIso !== $weekday) {
                $startsOn->addDay();
            }
        }

        // Valt de bezorgdag op een feestdag, dan schuift hij een week op, net als
        // een ophaling. Contractstart en bezorging schuiven samen: zou alleen de
        // rit opschuiven, dan betaalt de klant een week voor een container die er
        // nog niet staat.
        $startsOn = \App\Support\WorkingDays::nextSameWeekday($startsOn);

        $order->update([
            'sub_active_from'     => $startsOn->toDateString(),
            'sub_term_started_on' => $startsOn->toDateString(),
            'sub_pickup_weekday'  => $weekday,
            'state'               => Order::STATE_BEVESTIGD,
        ]);

        $order->refresh();

        // De bezorging is een rit, geen aparte order. Een abonnement is één
        // afspraak met de klant, dus de ritten eronder zijn bons op diezelfde
        // order. Deze rit brengt de container en vernietigt niets, dus hij levert
        // ook geen certificaat op.
        //
        // $startsOn staat hierboven al op een werkdag, dus de rit valt samen met
        // de contractstart.
        $delivery = \App\Models\Bon::firstOrCreate(
            ['order_id' => $order->id, 'scheduled_for' => $startsOn->toDateString()],
            [
                'bon_number'     => \App\Models\Bon::generateBonNumber(),
                'mode'           => \App\Models\Bon::MODE_BEZORGING,
                'planned_for'    => $startsOn->toDateString(),
                'planned_window' => 'flexibel',
            ]
        );
        $deliveryDate = $startsOn->copy();

        // Meteen inplannen in plaats van wachten op de cron van 02:30. Anders
        // toont de pagina een eerstvolgende ophaaldatum terwijl er onder
        // "ingeplande ophalingen" nog niets staat, en dat leest als een fout.
        try {
            \Illuminate\Support\Facades\Artisan::call('subscriptions:plan', ['--subscription' => $order->id]);
        } catch (\Throwable $e) {
            report($e);
        }

        try {
            Mail::to($order->customer_email)->send(new SubscriptionActivated($order));
        } catch (\Throwable $e) {
            report($e);
            return back()->with('status', 'Abonnement geactiveerd per '.$startsOn->format('d-m-Y')
                .', bezorgrit '.$delivery->bon_number.' ingepland, maar de bevestigingsmail is NIET verstuurd. Zie de logs.');
        }

        $firstPickup = $order->nextPickupDate();

        return back()->with('status', sprintf(
            'Abonnement geactiveerd. Bezorgrit %s ingepland op %s, dan begint ook de facturatie. Eerste ophaling %s. Bevestiging verstuurd naar %s. Eerste factuur loopt van %s t/m %s.',
            $delivery->bon_number,
            $deliveryDate->format('d-m-Y'),
            $firstPickup ? $firstPickup->format('d-m-Y') : 'onbekend',
            $order->customer_email,
            $startsOn->format('d-m-Y'),
            $order->subPeriodEnd($startsOn)->format('d-m-Y'),
        ));
    }

    /**
     * Zet een geactiveerd abonnement terug naar een openstaande aanvraag.
     *
     * Voor een verkeerde goedkeuring, en om te kunnen testen. Weigert zodra er
     * iets onomkeerbaars is gebeurd: een gereden ophaling heeft een bon, en een
     * verstuurde factuur staat in de boekhouding. Terugzetten zou dat wissen
     * terwijl de klant het al heeft gezien. In dat geval is opzeggen de juiste
     * weg, want dat laat het verleden staan.
     *
     * De aanvraaggegevens blijven: looptijd, frequentie, prijs en klant. Alleen
     * alles wat bij het activeren is ontstaan gaat weg.
     */
    public function resetSubscription(Request $request, Order $order)
    {
        abort_unless($order->isAbonnement(), 422, 'Only subscriptions can be reset.');
        abort_unless($order->sub_active_from !== null, 422, 'This subscription is not active.');
        abort_unless($order->canResetToPending(), 422,
            'Er is al gereden of gefactureerd op dit abonnement. Zeg het op in plaats van het terug te zetten.');

        $dropped = $order->bons()->delete();

        $order->update([
            'sub_active_from'          => null,
            'sub_term_started_on'      => null,
            'sub_pickup_weekday'       => null,
            'sub_renewal_notified_at'  => null,
            'sub_last_invoiced_period' => null,
            'sub_terminated_at'        => null,
            'sub_ends_on'              => null,
            'state'                    => Order::STATE_NIEUW,
        ]);

        return back()->with('status', sprintf(
            'Abonnement teruggezet naar aanvraag. %d ingeplande ophaling(en) verwijderd. De klant is hierover niet gemaild.',
            $dropped,
        ));
    }

    /**
     * Wijzig de vaste ophaaldag van een lopend abonnement.
     *
     * Toekomstige ophalingen die nog niet gereden zijn worden weggegooid, zodat
     * de planner ze vannacht opnieuw aanmaakt op de nieuwe dag. Ophalingen met
     * een bon blijven staan: die zijn geweest, of staan op het punt te gebeuren,
     * en daar hoort geen administratie achteraf overheen.
     */
    public function changePickupDay(Request $request, Order $order)
    {
        abort_unless($order->isAbonnement(), 422, 'Only subscriptions have a pickup day.');
        abort_unless($order->isRunning(), 422, 'This subscription is not running.');

        $data = $request->validate([
            'pickup_weekday' => ['required', \Illuminate\Validation\Rule::in(array_keys(Order::PICKUP_WEEKDAYS))],
        ]);

        // Vóór de wijziging vastleggen, anders staat er in de mail twee keer
        // dezelfde dag.
        $previous = $order->subPickupWeekdayLabel();

        if ((int) $data['pickup_weekday'] === $order->subPickupWeekday()) {
            return back()->with('status', 'Dat was al de ophaaldag, er is niets gewijzigd.');
        }

        $order->update(['sub_pickup_weekday' => (int) $data['pickup_weekday']]);

        // Alleen ophalingen opnieuw laten inplannen. De bezorgrit blijft staan:
        // die hangt niet aan het ophaalritme en is misschien al met de klant
        // afgesproken.
        $dropped = $order->pickups()
            ->whereNull('picked_up_at')
            ->whereDate('planned_for', '>=', now()->toDateString())
            ->delete();

        $order->refresh();

        $message = sprintf(
            'Ophaaldag gewijzigd van %s naar %s. %d nog niet gereden ophaling(en) verwijderd, de planner zet ze vannacht opnieuw klaar.',
            $previous,
            $order->subPickupWeekdayLabel(),
            $dropped,
        );

        // De klant zet zijn container klaar op de dag die hij kent. Zonder mail
        // staat hij op de verkeerde dag buiten, of juist niet.
        try {
            Mail::to($order->customer_email)->send(new SubscriptionPickupDayChanged($order, $previous));
            $message .= ' Klant is gemaild.';
        } catch (\Throwable $e) {
            report($e);
            $message .= ' LET OP: de klant is NIET gemaild, zie de logs.';
        }

        return back()->with('status', $message);
    }

    /**
     * Verleng of wissel de termijn, nadat de klant op de verlengmail heeft
     * gereageerd. Dekt alle drie de antwoorden: nog een jaar vooruit, nog een
     * vaste termijn, of terug naar een vaste termijn vanuit maandelijks.
     *
     * De nieuwe termijn begint de dag na de huidige, zodat er geen gat of
     * overlap ontstaat in de facturatie. Loopt er geen termijn meer (de klant
     * zit al op maandelijks), dan start hij vandaag.
     */
    public function renewSubscription(Request $request, Order $order)
    {
        abort_unless($order->isAbonnement(), 422, 'Only subscriptions can be renewed.');
        abort_unless($order->isRunning(), 422, 'This subscription is not running.');
        abort_if($order->sub_terminated_at !== null, 422, 'This subscription has been terminated.');

        // Drie keuzes die de klant op de verlengmail kan maken: nog een jaar
        // vooruit, nog een vaste termijn, of overstappen naar Flex. Opzeggen is
        // de aparte knop. Reageert de klant niet, dan zet de cron hem op Flex.
        $data = $request->validate([
            'term' => ['required', \Illuminate\Validation\Rule::in(['vast', 'jaar', 'flex'])],
        ]);

        $current = $order->subRenewalDate();
        $startsOn = $current ? $current->copy()->addDay() : now()->startOfDay();

        $order->update([
            'sub_term'                => $data['term'],
            'sub_price_excl_btw'      => config("desnipperaar.subscription.prices.{$data['term']}.{$order->sub_freq}")
                                          ?? $order->sub_price_excl_btw,
            'sub_term_started_on'     => $startsOn->toDateString(),
            'sub_renewal_notified_at' => null,
        ]);

        $order->refresh();

        return back()->with('status', sprintf(
            'Termijn gewijzigd naar %s, ingaand %s en lopend tot %s.',
            $order->subTermLabel(),
            $startsOn->format('d-m-Y'),
            $order->subRenewalDate()?->format('d-m-Y') ?? 'onbepaald',
        ));
    }

    /**
     * Zeg een lopend abonnement op. Nooit per direct: het loopt door tot de
     * eerste datum die de minimumtermijn en de lopende maand toestaan. Tot die
     * datum wordt gewoon doorgefactureerd, want de klant houdt de container.
     */
    public function terminateSubscription(Request $request, Order $order)
    {
        abort_unless($order->isAbonnement(), 422, 'Only subscriptions can be terminated.');
        abort_unless($order->sub_active_from !== null, 422, 'This subscription is not active yet.');
        abort_if($order->sub_terminated_at !== null, 422, 'This subscription has already been terminated.');

        $endsOn = $order->earliestTerminationDate();

        $order->update([
            'sub_terminated_at' => now(),
            'sub_ends_on'       => $endsOn->toDateString(),
        ]);

        $order->refresh();

        // De container moet ook weer terug. Dat stond tot nu toe alleen in de
        // opzegmail en werd nergens ingepland, dus het hing van iemands geheugen
        // af. Als bon op dezelfde order, op of na de einddatum.
        $retourDatum = \App\Support\WorkingDays::nextSameWeekday($endsOn);
        $retour = \App\Models\Bon::firstOrCreate(
            ['order_id' => $order->id, 'scheduled_for' => $endsOn->toDateString()],
            [
                'bon_number'     => \App\Models\Bon::generateBonNumber(),
                'mode'           => \App\Models\Bon::MODE_RETOUR,
                'planned_for'    => $retourDatum->toDateString(),
                'planned_window' => 'flexibel',
            ]
        );

        // Geplande ophalingen na de einddatum vervallen; de klant heeft de
        // container dan niet meer.
        $order->bons()
            ->where('mode', \App\Models\Bon::MODE_OPHAAL)
            ->whereNull('picked_up_at')
            ->whereDate('planned_for', '>', $endsOn->toDateString())
            ->delete();

        $message = 'Abonnement opgezegd per '.$endsOn->format('d-m-Y').'. Retourrit '.$retour->bon_number.' ingepland op '.$retourDatum->format('d-m-Y').'.';
        if ($order->owesReturnCost()) {
            $message .= ' € '.number_format((float) config('desnipperaar.subscription.return_cost'), 2, ',', '.')
                .' retourkosten komen op de slotfactuur.';
        }

        try {
            Mail::to($order->customer_email)->send(new SubscriptionTerminated($order));
            $message .= ' Bevestiging verstuurd naar '.$order->customer_email.'.';
        } catch (\Throwable $e) {
            report($e);
            $message .= ' LET OP: de bevestigingsmail is NIET verstuurd, zie de logs.';
        }

        return back()->with('status', $message);
    }

    /**
     * Handmatig een offerte-aanvraag vastleggen. Niet elke aanvraag komt via het
     * formulier op de site binnen: de meeste mailen of bellen gewoon. Zonder deze
     * pagina moest daarvoor een order worden aangemaakt, die dan van het verkeerde
     * type was en dus nooit in /offertes verscheen.
     */
    public function createOfferte(Request $request)
    {
        $preselected = null;
        if ($request->filled('customer')) {
            $c = Customer::find($request->integer('customer'));
            if ($c) {
                $preselected = [
                    'id' => $c->id, 'name' => $c->name, 'company' => $c->company,
                    'email' => $c->email, 'phone' => $c->phone,
                    'address' => $c->address, 'postcode' => $c->postcode,
                    'city' => $c->city, 'reference' => $c->reference,
                    'locale' => $c->locale,
                ];
            }
        }

        return view('offertes.create', compact('preselected'));
    }

    public function storeOfferte(Request $request)
    {
        $rules = [
            'customer_id'     => 'nullable|exists:customers,id',
            'locale'          => 'nullable|in:nl,en,fr,es',
            'delivery_mode'   => 'required|in:ophaal,breng,mobiel',
            'box_count'       => 'nullable|integer|min:0',
            'container_count' => 'nullable|integer|min:0',
            'media'           => 'nullable|array:' . implode(',', array_keys(\App\Support\Pricing::mediaTiers())),
            'media.*'         => 'nullable|integer|min:0|max:100000',
            'draft_lines'     => 'nullable|boolean',
            'branche'         => 'nullable|string|max:255',
            'materiaal'       => 'nullable|string|max:255',
            'volume'          => 'nullable|string|max:255',
            'termijn'         => 'nullable|string|max:255',
            'gevonden_via'    => 'nullable|string|max:255',
            'bericht'         => 'nullable|string|max:5000',
            'notify'          => 'nullable|boolean',
        ];

        if (blank($request->input('customer_id'))) {
            $rules['new_customer.name']     = 'required|string|max:255';
            $rules['new_customer.email']    = 'required|email';
            $rules['new_customer.company']  = 'nullable|string|max:255';
            $rules['new_customer.phone']    = 'nullable|string|max:50';
            $rules['new_customer.address']  = 'nullable|string|max:255';
            $rules['new_customer.postcode'] = ['nullable','string','max:10','regex:/^\d{4}\s?[A-Za-z]{2}$/'];
            $rules['new_customer.city']     = 'nullable|string|max:100';
        }

        $validated = $request->validate($rules, [
            'new_customer.postcode.regex' => 'Postcode moet NL-formaat zijn (bv. 1034 AB).',
        ]);

        $locale = $validated['locale'] ?? 'nl';

        $customer = filled($validated['customer_id'] ?? null)
            ? Customer::findOrFail($validated['customer_id'])
            : Customer::firstOrCreate(
                ['email' => strtolower(trim($validated['new_customer']['email']))],
                [
                    'name'     => $validated['new_customer']['name'],
                    'company'  => $validated['new_customer']['company']  ?? null,
                    'phone'    => $validated['new_customer']['phone']    ?? null,
                    'address'  => $validated['new_customer']['address']  ?? null,
                    'postcode' => strtoupper(preg_replace('/\s+/', '', $validated['new_customer']['postcode'] ?? '')) ?: null,
                    'city'     => $validated['new_customer']['city']     ?? null,
                    'branche'  => $validated['branche'] ?? null,
                    'locale'   => $locale,
                ]
            );

        // Zelfde opbouw als een aanvraag via het formulier op de site, zodat een
        // handmatig vastgelegde aanvraag op de detailpagina hetzelfde leest.
        $notes = collect([
            'Type: offerte op maat (handmatig vastgelegd)',
            $customer->company                  ? 'Bedrijf: '      . $customer->company         : null,
            ! empty($validated['branche'])      ? 'Branche: '      . $validated['branche']      : null,
            ! empty($validated['gevonden_via']) ? 'Gevonden via: ' . $validated['gevonden_via'] : null,
            ! empty($validated['materiaal'])    ? 'Materiaal: '    . $validated['materiaal']    : null,
            ! empty($validated['volume'])       ? 'Volume: '       . $validated['volume']       : null,
            ! empty($validated['termijn'])      ? 'Termijn: '      . $validated['termijn']      : null,
            ! empty($validated['bericht'])      ? "\n"             . $validated['bericht']      : null,
        ])->filter()->implode("\n");

        // Alleen dragers met een aantal, zodat een order geen rij met nul kwijt
        // hoeft te bewaren. De rekenmachine op het formulier stuurt ze allemaal.
        $media = collect($validated['media'] ?? [])
            ->map(fn ($qty) => (int) $qty)
            ->filter(fn ($qty) => $qty > 0)
            ->all();

        $boxes      = (int) ($validated['box_count'] ?? 0);
        $containers = (int) ($validated['container_count'] ?? 0);

        /**
         * De berekening als concept-offerteregels, zodat het offerteformulier op
         * de detailpagina ingevuld openstaat in plaats van leeg. Het blijft een
         * concept: er gaat niets naar de klant tot je daar op versturen drukt, en
         * elke regel is daar nog te wijzigen of te verwijderen.
         */
        $draftLines = null;
        if ($request->boolean('draft_lines')) {
            $snapshot = \App\Support\Pricing::snapshot($boxes, $containers, $media, false, false);
            $draftLines = collect(array_merge($snapshot['lines'], $snapshot['media_lines']))
                ->map(fn ($l) => [
                    'label'    => $l['label'],
                    'qty'      => (float) $l['qty'],
                    'unit'     => (float) $l['unit'],
                    'subtotal' => (float) $l['subtotal'],
                    'optional' => false,
                    'editable' => false,
                ])
                ->values()
                ->all();
            $draftLines = $draftLines ?: null;
        }

        $quoteRef = Order::generateQuoteReference();
        $order = Order::create([
            'order_number'       => $quoteRef,
            'quote_reference'    => $quoteRef,
            'type'               => Order::TYPE_QUOTE,
            'customer_id'        => $customer->id,
            'created_by_user_id' => $request->user()?->id,
            'customer_name'      => $customer->name,
            'customer_email'     => $customer->email,
            'customer_phone'     => $customer->phone,
            'customer_address'   => $customer->address,
            'customer_postcode'  => $customer->postcode,
            'customer_city'      => $customer->city,
            'customer_reference' => $customer->reference,
            'delivery_mode'      => $validated['delivery_mode'],
            'box_count'          => $boxes,
            'container_count'    => $containers,
            'media_items'        => $media ?: null,
            'quote_lines'        => $draftLines,
            'notes'              => $notes,
            'state'              => Order::STATE_NIEUW,
            'locale'             => $locale,
        ]);

        $message = 'Offerte-aanvraag '.$order->order_number.' aangemaakt. Stel hieronder de offerte samen en verstuur hem.';
        if ($draftLines) {
            $message .= ' De berekening staat als concept in het offerteformulier, er is nog niets verstuurd.';
        }

        // De klant heeft ons zelf gemaild, dus een ontvangstbevestiging is hier
        // een keuze en geen automatisme: bij een mail van vijf minuten geleden is
        // hij overbodig, bij een telefoontje van vorige week juist niet.
        if ($request->boolean('notify')) {
            try {
                Mail::to($order->customer_email)->send(new QuoteRequested($order, $request->user()));
                $message .= ' Ontvangstbevestiging verstuurd naar '.$order->customer_email.'.';
            } catch (\Throwable $e) {
                report($e);
                $message .= ' LET OP: de ontvangstbevestiging is NIET verstuurd, zie de logs.';
            }
        }

        return redirect()->route('orders.show', $order)->with('status', $message);
    }

    public function create(Request $request)
    {
        $preselected = null;
        if ($request->filled('customer')) {
            $c = Customer::find($request->integer('customer'));
            if ($c) {
                $preselected = [
                    'id' => $c->id, 'name' => $c->name, 'company' => $c->company,
                    'email' => $c->email, 'phone' => $c->phone,
                    'address' => $c->address, 'postcode' => $c->postcode,
                    'city' => $c->city, 'reference' => $c->reference,
                ];
            }
        }
        $drivers = \App\Models\Driver::active()->orderBy('name')->get(['id','name','license_last4']);
        return view('orders.create', compact('preselected', 'drivers'));
    }

    /**
     * Een eigen tijdvak komt in drie velden binnen: de keuze "eigen" in
     * pickup_window, plus een begin- en een eindtijd. Achter dit punt kent
     * pickup_window maar één klokvorm, "HH:MM-HH:MM", dus zetten wij de drie
     * velden hier om tot die ene waarde voordat de regex ernaar kijkt.
     *
     * De velden zijn tijdinvoer, zodat ook 09:30 of 13:15 kan. De browser
     * stuurt "09:30", maar 9.30 of 9 met de hand nemen wij ook aan.
     *
     * Zo staat er in de database, op de bon en in de mail precies één notatie,
     * of iemand nu een vast uurblok koos of zelf 09:30 tot 13:00 afsprak. De
     * planning hoeft er dus ook niets voor te leren: occupancy() leest het
     * bereik dat er staat en zet alle blokken ertussen op bezet.
     */
    private function mergeCustomWindow(Request $request): void
    {
        if ($request->input('pickup_window') !== 'eigen') {
            return;
        }

        $start = $this->minutesOfDay($request->input('pickup_window_start'));
        $end   = $this->minutesOfDay($request->input('pickup_window_end'));

        // Het einde moet later zijn dan het begin, anders staat er een tijdvak
        // van nul of van min zoveel uur in de mail naar de klant.
        if ($start === null || $end === null || $end <= $start) {
            throw ValidationException::withMessages([
                'pickup_window' => 'Een eigen tijdvak loopt van een begin- naar een latere eindtijd, binnen 00:00 en 23:59.',
            ]);
        }

        $request->merge([
            'pickup_window' => sprintf('%02d:%02d-%02d:%02d',
                intdiv($start, 60), $start % 60, intdiv($end, 60), $end % 60),
        ]);
    }

    /**
     * "09:30", "9.30", "9:30" of "9" als minuten na middernacht, of null als
     * het geen tijd op één dag is.
     */
    private function minutesOfDay(mixed $value): ?int
    {
        if (! preg_match('/^\s*(\d{1,2})(?:[:.](\d{2}))?\s*$/', (string) $value, $m)) {
            return null;
        }

        $h = (int) $m[1];
        $i = (int) ($m[2] ?? 0);

        return ($h <= 23 && $i <= 59) ? $h * 60 + $i : null;
    }

    public function store(Request $request)
    {
        $rules = [
            'customer_id'    => 'nullable|exists:customers,id',
            'delivery_mode'  => 'required|in:ophaal,breng,mobiel',
            'box_count'      => 'nullable|integer|min:0',
            'container_count'=> 'nullable|integer|min:0',
            'pickup_date'    => 'nullable|date|after_or_equal:today',
            'pickup_window'  => ['nullable', 'regex:/^(flexibel|ochtend|middag|avond|([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d)$/'],
            'first_box_free' => 'nullable|boolean',
            'notes'          => 'nullable|string|max:5000',
            'driver_id'      => 'nullable|exists:drivers,id',
        ];

        // Only validate inline-new-customer fields when no existing customer selected.
        if (blank($request->input('customer_id'))) {
            $rules['new_customer.name']     = 'required|string|max:255';
            $rules['new_customer.email']    = 'required|email';
            $rules['new_customer.company']  = 'nullable|string|max:255';
            $rules['new_customer.phone']    = 'nullable|string|max:50';
            $rules['new_customer.address']  = 'nullable|string|max:255';
            $rules['new_customer.postcode'] = ['nullable','string','max:10','regex:/^\d{4}\s?[A-Za-z]{2}$/'];
            $rules['new_customer.city']     = 'nullable|string|max:100';
        }

        $this->mergeCustomWindow($request);

        $validated = $request->validate($rules, [
            'new_customer.postcode.regex' => 'Postcode moet NL-formaat zijn (bv. 1034 AB).',
        ]);

        $customer = $validated['customer_id'] ?? null
            ? Customer::find($validated['customer_id'])
            : Customer::firstOrCreate(
                ['email' => $validated['new_customer']['email']],
                [
                    'name'     => $validated['new_customer']['name'],
                    'company'  => $validated['new_customer']['company']  ?? null,
                    'phone'    => $validated['new_customer']['phone']    ?? null,
                    'address'  => $validated['new_customer']['address']  ?? null,
                    'postcode' => strtoupper(preg_replace('/\s+/', '', $validated['new_customer']['postcode'] ?? '')) ?: null,
                    'city'     => $validated['new_customer']['city']     ?? null,
                ]
            );

        $postcode = $customer->postcode;
        $numeric  = (int) substr($postcode ?? '', 0, 4);
        $pilot    = config('desnipperaar.pilot.enabled')
                 && $numeric >= config('desnipperaar.pilot.postcode_start')
                 && $numeric <= config('desnipperaar.pilot.postcode_end');

        $order = Order::create([
            'order_number'       => Order::generateOrderNumber(),
            'customer_id'        => $customer->id,
            'created_by_user_id' => $request->user()?->id,
            'customer_name'      => $customer->name,
            'customer_email'     => $customer->email,
            'customer_phone'     => $customer->phone,
            'customer_address'   => $customer->address,
            'customer_postcode'  => $postcode,
            'customer_city'      => $customer->city,
            'customer_reference' => $customer->reference,
            'delivery_mode'      => $validated['delivery_mode'],
            'box_count'          => $validated['box_count']       ?? 0,
            'container_count'    => $validated['container_count'] ?? 0,
            'pickup_date'        => $validated['pickup_date']     ?? null,
            'pickup_window'      => $validated['pickup_window']   ?? null,
            'notes'              => $validated['notes']           ?? null,
            'state'              => Order::STATE_NIEUW,
            'pilot'              => $pilot,
            'first_box_free'     => (bool) ($validated['first_box_free'] ?? false),
        ]);

        // Bon is NOT created here — created during the "Plan ophaling" step.
        // (The driver_id field on the form, if any, is saved in notes for the planner.)

        try {
            Mail::to($order->customer_email)->send(new OrderCreated($order, $request->user()));
        } catch (\Throwable $e) {
            report($e);
        }

        return redirect()->route('orders.show', $order);
    }

    public function show(Order $order)
    {
        // Abonnementen hebben hun eigen pagina. Oude links (mails, bookmarks,
        // de SalesAlert) blijven zo werken zonder dat deze pagina weer moet weten
        // wat een abonnement is.
        if ($order->isAbonnement()) {
            return redirect()->route('abonnementen.show', $order);
        }

        $order->load(['customer', 'createdBy', 'bons.driver', 'bons.seals', 'certificate', 'invoices']);
        $drivers = Driver::active()->orderBy('name')->get(['id','name','license_last4','signature_path']);
        $availableTransitions = $this->nextStates($order);

        $buildQuote = function ($boxes, $containers, $media) use ($order) {
            $q = \App\Support\Pricing::quote((int) $boxes, (int) $containers, (bool) $order->pilot, (bool) $order->first_box_free);
            foreach ((array) $media as $k => $qty) {
                $line = \App\Support\Pricing::mediaLine($k, (int) $qty);
                if ($line !== null) {
                    $q['lines'][] = $line;
                }
            }
            $pickupCost = (float) ($order->pickup_cost ?? 0);
            if ($pickupCost > 0) {
                $q['lines'][] = ['label' => \App\Support\Pricing::soonerPickupLabel($order->pickup_km), 'kind' => 'pickup', 'qty' => 1, 'unit' => $pickupCost, 'subtotal' => $pickupCost];
            }
            if ($order->keepsContainer()) {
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
        };

        /**
         * De kortingscode in het prijsoverzicht, met btw en totaal over het bedrag
         * na korting. Buiten buildQuote(), zodat een op maat gemaakte offerte hem
         * ook krijgt in plaats van hem stil te laten vallen.
         */
        $applyCoupon = function (array $q) use ($order) {
            $q['coupon'] = null;
            if (! $order->hasCoupon()) {
                return $q;
            }

            $bedrag = min(round((float) $order->coupon_discount, 2), (float) $q['subtotal']);
            if ($bedrag <= 0) {
                return $q;
            }

            // Via couponLine(), zodat de controle of "25% × € 219,00" ook echt
            // uitkomt op één plek staat.
            $line = \App\Support\Pricing::couponLine(
                $order->coupon_code,
                $bedrag,
                $order->coupon_type,
                $order->coupon_value !== null ? (float) $order->coupon_value : null,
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
        };

        $quote = $buildQuote($order->box_count, $order->container_count, $order->media_items ?? []);

        // Accepted custom quote: show the agreed itemised lines instead of a box recompute.
        if (! empty($order->quote_lines)) {
            $qlines = collect($order->quote_lines)->map(fn ($l) => [
                'label'    => $l['label'] ?? '',
                'qty'      => $l['qty'] ?? 1,
                'unit'     => $l['unit'] ?? 0,
                'subtotal' => $l['subtotal'] ?? 0,
            ])->all();
            $qsub  = (float) ($order->quoted_amount_excl_btw ?? array_sum(array_column($qlines, 'subtotal')));
            $quote = [
                'lines'    => $qlines,
                'subtotal' => $qsub,
                'vat'      => round($qsub * 0.21, 2),
                'total'    => round($qsub * 1.21, 2),
            ];
        }
        $quote = $applyCoupon($quote);

        $hasSignedBon = $order->bons->whereNotNull('picked_up_at')->isNotEmpty();

        // If a bon exists with actuals that differ from the order, also compute the actual quote.
        $actualQuote = null;
        $bonWithActuals = $order->bons->first(fn ($b) =>
            $b->actual_boxes !== null || $b->actual_containers !== null || !empty($b->actual_media)
        );
        if ($bonWithActuals) {
            $boxes = $bonWithActuals->actual_boxes ?? $order->box_count;
            $cntrs = $bonWithActuals->actual_containers ?? $order->container_count;
            $media = !empty($bonWithActuals->actual_media) ? $bonWithActuals->actual_media : ($order->media_items ?? []);

            $mediaKeys = ['hdd', 'ssd', 'usb', 'phone', 'laptop', 'printer', 'tape'];
            $orderedMediaInt = array_map('intval', array_merge(array_fill_keys($mediaKeys, 0), (array) ($order->media_items ?? [])));
            $actualMediaInt  = array_map('intval', array_merge(array_fill_keys($mediaKeys, 0), (array) $media));
            ksort($orderedMediaInt); ksort($actualMediaInt);

            if ((int) $boxes !== (int) $order->box_count
                || (int) $cntrs !== (int) $order->container_count
                || $orderedMediaInt !== $actualMediaInt) {
                $actualQuote = $applyCoupon($buildQuote($boxes, $cntrs, $media));
            }
        }

        return view('orders.show', compact('order', 'availableTransitions', 'quote', 'hasSignedBon', 'drivers', 'actualQuote'));
    }

    public function confirmPickup(Request $request, Order $order)
    {
        $this->mergeCustomWindow($request);

        $data = $request->validate([
            'driver_id'        => 'required|exists:drivers,id',
            'pickup_date'      => 'required|date|after_or_equal:today',
            'pickup_window'    => ['required', 'regex:/^(flexibel|ochtend|middag|avond|([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d)$/'],
            'duration_minutes' => 'nullable|integer|min:5|max:480',
            'pickup_note'      => 'nullable|string|max:2000',
        ]);

        $driver = Driver::findOrFail($data['driver_id']);
        \App\Services\PickupAssigner::attach($order, $driver);

        // Stond er al een afspraak, dan is dit een wijziging en niet de eerste
        // bevestiging. De mail zegt dat ook, ongeacht wie hem verzet.
        $moved = $order->pickup_date
            && ($order->pickup_date->toDateString() !== $data['pickup_date']
                || $order->pickup_window !== $data['pickup_window']);
        $previous = $moved
            ? trim($order->pickup_date->format('d-m-Y').' '.($order->pickup_window ?? ''))
            : null;

        $order->update([
            'pickup_date'      => $data['pickup_date'],
            'pickup_window'    => $data['pickup_window'],
            'pickup_note'      => $data['pickup_note'] ?? null,
            'duration_minutes' => $data['duration_minutes'] ?? $order->duration_minutes,
            'state'            => Order::STATE_BEVESTIGD,
            'public_token'     => $order->public_token ?: Str::random(40),
        ]);

        // Ritten onder een abonnement krijgen geen bevestigingsmail. De klant
        // kent zijn schema al uit de activatiemail en krijgt de dag ervoor een
        // herinnering, toegesneden op brengen of halen. PickupConfirmed heet
        // bovendien "Ophaalmoment bevestigd", wat bij een bezorging het
        // omgekeerde zegt van wat er gebeurt.
        //
        // Hierdoor is het ook eenduidig wat er op de orderpagina mag staan: bij
        // een abonnementsrit is er nooit een bevestigingsmail verstuurd.
        if ($order->isAbonnement()) {
            $wat = 'Rit';

            return back()->with('status',
                "{$wat} gepland met {$driver->name}. Geen bevestigingsmail: de klant krijgt de dag ervoor een herinnering.");
        }

        try {
            Mail::to($order->customer_email)
                ->send(new PickupConfirmed($order->fresh()->load('customer'), $request->user(), $previous));
            $wat = $previous ? 'wijzigingsmail' : 'bevestigingsmail';

            return back()->with('status', "Ophaling gepland en {$wat} verstuurd naar {$order->customer_email}.");
        } catch (\Throwable $e) {
            report($e);
            return back()->withErrors(['mail' => 'Planning opgeslagen maar mail kon niet worden verstuurd: ' . $e->getMessage()]);
        }
    }

    /**
     * De momenten die wij deze klant kunnen aanbieden, als JSON voor het paneel
     * op de orderpagina.
     *
     * Hier staat alles in, ook de uurblokken die bezet zijn, met de reden erbij.
     * Dat is het verschil met wat de klant straks te zien krijgt: die kiest uit
     * de drie voorstellen, jij wilt kunnen zien waarom een uur niet kan.
     *
     * De voorstellen gaan wel mee, en het zijn dezelfde. Zou het paneel zelf een
     * lijstje uitrekenen, dan kon het iets anders tonen dan de klant te zien
     * krijgt, en dan is het paneel geen voorbeeld meer.
     */
    public function slots(Request $request, Order $order, \App\Services\SlotFinder $finder)
    {
        $duration = $request->integer('duration');
        $result = $finder->forOrder($order, $duration > 0 ? min($duration, 480) : null);
        $result['best'] = $finder->bestSlots($result['slots'], soonestFirst: $order->pickup_choice === 'spoed');

        return response()->json($result);
    }

    /**
     * De klant uitnodigen om zelf een ophaalmoment te kiezen.
     *
     * Met de hand vanuit de order, want de knop staat nog niet in de
     * orderbevestiging. Zo kunnen wij per klant kijken of het werkt voordat
     * iedereen hem krijgt.
     *
     * Wij weigeren te sturen als er niets te kiezen valt. Een uitnodiging die
     * leidt naar "er staat al een moment gepland" of naar een opgehaalde order is
     * erger dan geen uitnodiging.
     */
    public function sendPlanLink(Order $order)
    {
        if ($order->isAbonnement()) {
            return back()->with('error', 'Een abonnement heeft vaste ophaaldagen, daar valt niets los te plannen.');
        }
        if ($order->isCanceled()) {
            return back()->with('error', 'Deze opdracht is geannuleerd, er valt niets te plannen.');
        }
        if (in_array($order->state, [Order::STATE_OPGEHAALD, Order::STATE_VERNIETIGD, Order::STATE_AFGESLOTEN], true)) {
            return back()->with('error', 'Deze opdracht is al opgehaald of afgerond.');
        }
        if ($order->pickup_date) {
            return back()->with('error', 'Er staat al een ophaalmoment gepland. Verzetten doen wij zelf; maak de datum eerst leeg als de klant opnieuw moet kiezen.');
        }
        if (! $order->customer_email) {
            return back()->with('error', 'Deze order heeft geen e-mailadres.');
        }
        if (! $order->public_token) {
            return back()->with('error', 'Deze order heeft geen planlink. Oudere orders missen die soms.');
        }

        try {
            Mail::to($order->customer_email)->send(new \App\Mail\PickupPlanInvite($order->loadMissing('customer')));
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'Versturen mislukt: '.$e->getMessage());
        }

        $order->forceFill(['pickup_plan_invited_at' => now()])->save();

        return back()->with('status', 'Planlink gestuurd naar '.$order->customer_email.'.');
    }

    /**
     * Vraag de klant om een Google-review, per mail of per WhatsApp.
     *
     * Pas als de klus achter de rug is, want daarvoor valt er niets te
     * beoordelen. En niet bij een geannuleerde order: die klant heeft ons werk
     * nooit gezien.
     *
     * De twee kanalen lopen hier samen omdat de vraag dezelfde is en er maar één
     * plek mag zijn die vastlegt dat hij gesteld is. Wat erna gebeurt verschilt
     * wel: de mail gaat direct de deur uit, het appje wordt in WhatsApp
     * klaargezet en verstuur je daar zelf.
     *
     * De knop blijft daarna staan zodat je hem bewust nog eens kunt sturen, maar
     * de orderpagina zet erbij wanneer de vraag eruit ging en langs welk kanaal.
     */
    /**
     * Stop de huur van een container die bij de klant stond. Vanaf de maand die
     * na deze datum begint maakt containers:invoice-rent geen factuur meer; een
     * maand die al liep blijft gefactureerd.
     */
    public function containerCollected(Request $request, Order $order)
    {
        if (! $order->keepsContainer() || ! $order->container_keep_since) {
            return back()->with('error', 'Bij deze order staat geen container bij de klant.');
        }

        $data = $request->validate([
            'container_collected_on' => 'required|date|after_or_equal:'.$order->container_keep_since->toDateString(),
        ]);

        $order->update(['container_collected_on' => $data['container_collected_on']]);

        return back()->with('success', 'Container opgehaald, de huur is gestopt.');
    }

    public function askReview(Request $request, Order $order)
    {
        $channel = $request->input('channel') === 'whatsapp' ? 'whatsapp' : 'mail';

        if ($order->isCanceled()) {
            return back()->with('error', 'Deze opdracht is geannuleerd, daar valt niets over te reviewen.');
        }
        if (! in_array($order->state, [Order::STATE_OPGEHAALD, Order::STATE_VERNIETIGD, Order::STATE_AFGESLOTEN], true)) {
            return back()->with('error', 'Het werk is nog niet gedaan. Vraag pas om een review als er is opgehaald.');
        }
        if (! config('desnipperaar.review.url')) {
            return back()->with('error', 'Er staat geen reviewlink ingesteld (GOOGLE_REVIEW_URL).');
        }

        return $channel === 'whatsapp'
            ? $this->askReviewViaWhatsApp($request, $order)
            : $this->askReviewViaMail($request, $order);
    }

    private function askReviewViaMail(Request $request, Order $order)
    {
        if (! $order->customer_email) {
            return back()->with('error', 'Deze order heeft geen e-mailadres.');
        }

        try {
            Mail::to($order->customer_email)
                ->send(new ReviewRequested($order->loadMissing('customer'), $request->user()));
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'Versturen mislukt: '.$e->getMessage());
        }

        $order->forceFill([
            'review_requested_at'  => now(),
            'review_requested_via' => 'mail',
        ])->save();

        return back()->with('status', 'Reviewverzoek gemaild naar '.$order->customer_email.'.');
    }

    /**
     * Wij versturen niet zelf, wa.me opent met de tekst klaar. Vandaar dat de
     * stempel hier "klaargezet" betekent en niet "aangekomen", net als bij de
     * andere WhatsApp-sjablonen.
     */
    private function askReviewViaWhatsApp(Request $request, Order $order)
    {
        $number = WhatsApp::normalize($order->customer_phone);
        if (! $number) {
            return back()->with('error', 'Deze order heeft geen bruikbaar telefoonnummer voor WhatsApp.');
        }

        $body = collect(WhatsApp::templates($order))->firstWhere('key', 'review')['text'] ?? '';
        if ($body === '') {
            return back()->with('error', 'Er is geen reviewsjabloon voor deze order.');
        }

        $this->logWhatsAppMessage($order, $number, $body, $request->user()?->email);

        $order->forceFill([
            'review_requested_at'  => now(),
            'review_requested_via' => 'whatsapp',
        ])->save();

        return redirect()->away(WhatsApp::url($number, $body));
    }

    /**
     * Annuleer een order. Hij gaat niet door.
     *
     * Voor een klant die afbelt, een dubbele bestelling of een test. Alles wat
     * er nog aan open staat gaat mee van tafel, want anders blijft er ergens iets
     * hangen dat niemand meer verwacht:
     *
     *  - nog niet getekende bons verdwijnen, zodat er geen rit blijft staan die
     *    de chauffeur morgen op zijn lijst ziet;
     *  - openstaande facturen (concept of verstuurd) worden vervallen verklaard,
     *    zodat er geen rekening blijft staan voor werk dat niet gebeurt.
     *
     * Wat er niet gebeurt is verwijderen. De order blijft staan met de reden en
     * het moment erbij, want over twee weken belt de klant erover.
     */
    public function cancel(Request $request, Order $order)
    {
        if ($order->isAbonnement()) {
            return back()->withErrors(['cancel' =>
                'Een abonnement loopt door en wordt opgezegd, met een einddatum en een retourrit. Gebruik Opzeggen op de abonnementspagina.']);
        }

        if ($order->isCanceled()) {
            return back()->with('status', 'Order '.$order->order_number.' was al geannuleerd op '
                .$order->canceled_at?->format('d-m-Y H:i').'.');
        }

        if ($order->hasPaidInvoice()) {
            return back()->withErrors(['cancel' =>
                "Order {$order->order_number} heeft een betaalde factuur. Boek het bedrag terug met een creditfactuur, "
                .'dan staat de tegenboeking in de boeken.']);
        }

        if ($order->bons()->whereNotNull('picked_up_at')->exists()) {
            return back()->withErrors(['cancel' =>
                "Er is al een getekende bon op {$order->order_number}. De rit is gereden en het papier is bij ons, "
                .'dus dit is geen annulering meer. Rond de order af of crediteer de factuur.']);
        }

        $data = $request->validate([
            'reason' => 'nullable|string|max:300',
            'notify' => 'nullable|boolean',
        ]);

        $reason = trim((string) ($data['reason'] ?? '')) ?: null;

        // Ongereden ritten weg. Alleen die zonder handtekening, want hierboven is
        // al vastgesteld dat er geen getekende bon is.
        $dropped = $order->bons()->whereNull('picked_up_at')->delete();

        // Openstaande facturen vervallen. Een creditfactuur blijft staan: die
        // hoort bij een betaling die er ooit was en is geen openstaande rekening.
        $voided = 0;
        foreach ($order->invoices()->get() as $invoice) {
            if ($invoice->isCreditNote()
                || ! in_array($invoice->status, [\App\Models\Invoice::STATUS_DRAFT, \App\Models\Invoice::STATUS_SENT], true)) {
                continue;
            }
            $invoice->update(['status' => \App\Models\Invoice::STATUS_CANCELED]);
            $voided++;
        }

        $order->update([
            'state'         => Order::STATE_GEANNULEERD,
            'canceled_at'   => now(),
            'cancel_reason' => $reason,
        ]);

        $message = 'Order '.$order->order_number.' geannuleerd.';
        if ($dropped) {
            $message .= ' '.$dropped.' nog niet gereden bon(nen) verwijderd.';
        }
        if ($voided) {
            $message .= ' '.$voided.' openstaande factu'.($voided === 1 ? 'ur' : 'ren').' vervallen verklaard.';
        }

        $fresh = $order->fresh()->load('customer');

        // De klant. Alleen als erom gevraagd is: bij een dubbele bestelling of een
        // test heeft hij niets te horen, en dan is een annuleringsmail voor een
        // order die hij nooit bewust plaatste alleen maar verwarrend.
        $klantGemaild = false;
        if (! $request->boolean('notify')) {
            $message .= ' De klant is hierover niet gemaild.';
        } elseif (! $order->customer_email) {
            $message .= ' Geen e-mailadres op deze order, dus de klant is niet gemaild.';
        } else {
            try {
                Mail::to($order->customer_email)->send(new \App\Mail\OrderCancelled($fresh, $request->user()));
                $klantGemaild = true;
                $message .= ' Bevestiging gestuurd naar '.$order->customer_email.'.';
            } catch (\Throwable $e) {
                report($e);
                $message .= ' LET OP: de annuleringsmail is NIET verstuurd, zie de logs.';
            }
        }

        // Onszelf. Altijd, en los van de keuze hierboven: wie de planning rijdt
        // moet weten dat er een rit van de lijst af is, ook als de klant niets
        // hoeft te horen. Zelfde adres als de andere interne meldingen.
        $adminEmail = config('desnipperaar.notifications.admin_email');
        if ($adminEmail) {
            try {
                Mail::to($adminEmail)->send(new \App\Mail\OrderCancelledAlert(
                    $fresh,
                    $request->user(),
                    $dropped,
                    $voided,
                    $klantGemaild,
                ));
            } catch (\Throwable $e) {
                report($e);
                $message .= ' De interne melding kon niet worden verstuurd, zie de logs.';
            }
        }

        return back()->with('status', $message);
    }

    public function transition(Request $request, Order $order)
    {
        $to = $request->string('to');
        abort_unless(in_array($to, $this->nextStates($order)), 422, 'Invalid transition');
        $order->update(['state' => $to]);
        return back();
    }

    public function sendQuote(Request $request, Order $order)
    {
        // Abonnementen lopen door dezelfde offertemachinerie: de admin bevestigt
        // looptijd, frequentie en prijs met een offerte op maat, de klant
        // accepteert via dezelfde tokenpagina. Alleen de acceptatie verschilt,
        // zie QuoteAcceptController.
        abort_unless(
            in_array($order->type, [Order::TYPE_QUOTE, Order::TYPE_ABONNEMENT], true),
            422,
            'Only quote or subscription orders can have a quote sent.'
        );

        // Two distinct intents share this endpoint:
        //   offer   -> a binding quote with an amount + accept button
        //   message -> just extra info / a question from our side, no amount, no accept
        // Explicit intent (not "is the amount empty?") so a forgotten amount can't
        // silently downgrade a real offer to a message.
        $data = $request->validate([
            'intent'                 => 'required|in:offer,message',
            'quote_body'             => 'required|string|max:10000',
            'quote_valid_until'      => 'nullable|date|after:today',
            'lines'                  => 'nullable|array',
            'lines.*.label'          => 'nullable|string|max:255',
            'lines.*.qty'            => 'nullable|numeric|min:0|max:99999',
            'lines.*.unit'           => 'nullable|numeric|min:0|max:999999.99',
            'lines.*.optional'       => 'nullable|boolean',
            'lines.*.editable'       => 'nullable|boolean',
            'pickup_address'         => 'nullable|string|max:200',
            'pickup_postcode'        => ['nullable', 'string', 'max:12', 'regex:/^\d{4}\s?[A-Za-z]{2}$/'],
            'pickup_city'            => 'nullable|string|max:100',
        ], [
            'pickup_postcode.regex' => 'Postcode moet NL-formaat zijn (bv. 1034 AB).',
        ]);

        $isOffer = $data['intent'] === 'offer';

        // Afwijkend ophaaladres, ingevuld in het offerteformulier. Leeg = het
        // klantadres. Verhuist het punt waar de wagen heen rijdt, dan laat de
        // planning het opnieuw opzoeken (zelfde regel als OrderEditController).
        $pickup = [
            'pickup_address'  => trim((string) ($data['pickup_address'] ?? '')) ?: null,
            'pickup_postcode' => strtoupper(preg_replace('/\s+/', '', (string) ($data['pickup_postcode'] ?? ''))) ?: null,
            'pickup_city'     => trim((string) ($data['pickup_city'] ?? '')) ?: null,
        ];
        $oldPc = preg_replace('/\s+/', '', (string) $order->pickupLocation()['postcode']);
        $newPc = preg_replace('/\s+/', '', (string) (clone $order)->forceFill($pickup)->pickupLocation()['postcode']);
        if (strcasecmp($oldPc, $newPc) !== 0) {
            $pickup += ['lat' => null, 'lon' => null, 'geocoded_at' => null];
        }

        // Build itemised rows: keep only rows that carry a label. subtotal = qty * unit.
        // Optional rows are add-ons the customer can tick on the quote page, so they
        // are excluded from the base amount. Same shape as invoices.lines (+ optional).
        $lines = collect($data['lines'] ?? [])
            ->map(fn ($r) => [
                'label'    => trim($r['label'] ?? ''),
                'qty'      => (float) ($r['qty'] ?? 0),
                'unit'     => (float) ($r['unit'] ?? 0),
                'subtotal' => round((float) ($r['qty'] ?? 0) * (float) ($r['unit'] ?? 0), 2),
                'optional' => ! empty($r['optional']),
                'editable' => ! empty($r['editable']),
            ])
            ->filter(fn ($r) => $r['label'] !== '')
            ->values()
            ->all();

        // Base amount = mandatory (non-optional) rows only; optionals are added later
        // when the customer selects them on the quote page.
        $baseAmount = round(array_sum(array_map(
            fn ($r) => $r['optional'] ? 0 : $r['subtotal'], $lines
        )), 2);
        $anyLineValue = round(array_sum(array_column($lines, 'subtotal')), 2);

        // An offer is built entirely from rows: it needs at least one priced row.
        if ($isOffer && $anyLineValue <= 0) {
            return back()->withInput()->withErrors([
                'lines' => 'Een offerte heeft minimaal één offerteregel met een bedrag nodig.',
            ]);
        }

        $order->update($pickup + [
            'quoted_amount_excl_btw' => $isOffer ? $baseAmount : null,
            'quote_body'             => $data['quote_body'],
            'quote_lines'            => $isOffer && ! empty($lines) ? $lines : null,
            'quote_valid_until'      => $isOffer
                ? ($data['quote_valid_until'] ?? now()->addDays(14)->toDateString())
                : null,
            'quote_token'            => $order->quote_token ?? Str::random(64),
            'quote_sent_at'          => now(),
        ]);

        try {
            Mail::to($order->customer_email)->send(new QuoteSent($order));
            $noun = $isOffer ? 'Offerte' : 'Bericht';
            return back()->with('status', "{$noun} verzonden naar {$order->customer_email}.");
        } catch (\Throwable $e) {
            report($e);
            $noun = $isOffer ? 'offerte' : 'bericht';
            return back()->withErrors(['mail' => "Kon {$noun} niet versturen: " . $e->getMessage()]);
        }
    }

    /**
     * Zet de vervaldatum van een reeds verzonden offerte op een andere datum,
     * zonder de hele offerte opnieuw te versturen. Handig om een verlopen (of
     * bijna verlopen) offerte te verlengen als de klant later reageert. De
     * publieke offertepagina leest dezelfde datum, dus de wijziging werkt
     * meteen door. De klant wordt niet gemaild.
     */
    /**
     * De offerte als PDF op briefpapier. Inkoopafdelingen vragen daarom om een
     * nieuwe leverancier als crediteur aan te maken, de publieke offertelink
     * volstaat daar niet. De taal komt van de knop, zie offertes/pdf.
     */
    public function quotePdf(Request $request, Order $order)
    {
        abort_unless(
            in_array($order->type, [Order::TYPE_QUOTE, Order::TYPE_ABONNEMENT], true)
                && $order->quoted_amount_excl_btw !== null,
            404
        );
        $lang = $request->query('lang') === 'en' ? 'en' : 'nl';

        $pdf = Pdf::loadView('offertes.pdf', ['order' => $order, 'lang' => $lang])->setPaper('a4');
        return $pdf->stream("desnipperaar-{$order->order_number}.pdf");
    }

    public function updateQuoteValidUntil(Request $request, Order $order)
    {
        abort_unless(
            in_array($order->type, [Order::TYPE_QUOTE, Order::TYPE_ABONNEMENT], true),
            422,
            'Only quote or subscription orders have a quote validity date.'
        );
        abort_unless($order->quote_sent_at !== null, 422, 'Er is nog geen offerte verzonden.');

        $data = $request->validate([
            'quote_valid_until' => 'required|date|after:today',
        ]);

        $previous = $order->quote_valid_until?->format('d-m-Y') ?? '—';
        $order->update(['quote_valid_until' => $data['quote_valid_until']]);
        $order->refresh();

        $message = sprintf(
            'Vervaldatum offerte gewijzigd van %s naar %s.',
            $previous,
            $order->quote_valid_until->format('d-m-Y'),
        );

        // De klant mailen zodat hij de nieuwe deadline kent en de offerte alsnog
        // kan accepteren. Alleen bij een echte offerte (met bedrag) die nog niet
        // geaccepteerd is: een los bericht heeft geen acceptatielink, en na
        // acceptatie is de geldigheid niet meer relevant.
        if ($order->quoted_amount_excl_btw !== null && $order->quote_accepted_at === null) {
            try {
                Mail::to($order->customer_email)->send(new QuoteValidityUpdated($order));
                $message .= ' Klant is gemaild.';
            } catch (\Throwable $e) {
                report($e);
                $message .= ' LET OP: de klant is NIET gemaild, zie de logs.';
            }
        } else {
            $message .= ' Klant is niet gemaild.';
        }

        return back()->with('status', $message);
    }

    public function mail(Request $request, Order $order)
    {
        $data = $request->validate([
            'to' => 'nullable|email',
        ]);
        $to = $data['to'] ?? $order->customer_email;

        try {
            // Sender defaults to the order's creator — consistent no matter who clicks resend.
            Mail::to($to)->send(new OrderCreated($order));
            return back()->with('status', "Bevestiging verzonden naar {$to}.");
        } catch (\Throwable $e) {
            report($e);
            return back()->withErrors(['mail' => 'Kon mail niet versturen: ' . $e->getMessage()]);
        }
    }

    /**
     * Zet een WhatsApp-bericht klaar bij de klant.
     *
     * Het formulier heeft target="_blank", dus deze redirect landt in een nieuw
     * tabblad dat meteen doorgaat naar WhatsApp. De orderpagina zelf blijft
     * staan waar hij stond, inclusief openstaande wijzigingen in het
     * bewerkformulier.
     *
     * Wij loggen vóór de doorverwijzing, want daarna zijn wij de klant kwijt aan
     * WhatsApp en horen wij niets meer terug. Wat in Berichten staat is dus wat
     * jij hebt klaargezet, niet per se wat is verstuurd.
     */
    public function whatsapp(Request $request, Order $order)
    {
        $data = $request->validate([
            'to'   => ['required', 'string', 'max:32'],
            'body' => ['required', 'string', 'max:4000'],
        ]);

        $number = WhatsApp::normalize($data['to']);
        if (! $number) {
            return back()->withErrors(['whatsapp' => 'Dat is geen bruikbaar telefoonnummer voor WhatsApp.']);
        }

        $body = trim($data['body']);

        $this->logWhatsAppMessage($order, $number, $body, $request->user()?->email);

        return redirect()->away(WhatsApp::url($number, $body));
    }

    /**
     * Zet een klaargezet WhatsApp-bericht onder Berichten bij de order.
     *
     * Gedeeld door het uitklapmenu en de reviewknop, zodat een appje er in het
     * overzicht hetzelfde uitziet ongeacht welke knop het klaarzette.
     */
    private function logWhatsAppMessage(Order $order, string $number, string $body, ?string $fromEmail): void
    {
        OrderMessage::create([
            'order_id'    => $order->id,
            'direction'   => 'out',
            'channel'     => 'whatsapp',
            'from_email'  => $fromEmail,
            // Kolom heet to_email omdat er tot nu toe alleen mail in ging. Hier
            // staat het WhatsApp-nummer, en het kanaal ernaast vertelt welke van
            // de twee het is.
            'to_email'    => WhatsApp::display($number),
            'body_text'   => $body,
            'occurred_at' => now(),
        ]);
    }

    /**
     * Bij een bezorging halen wij niets op en vernietigen wij niets. Die rit is
     * klaar zodra de container staat, dus die springt van bevestigd naar
     * afgesloten. Zonder deze uitzondering zou een bezorging door "opgehaald" en
     * "vernietigd" moeten, en dat zijn twee statussen die nooit hebben
     * plaatsgevonden.
     */
    private function nextStates(Order $order): array
    {
        return match ($order->state) {
            Order::STATE_NIEUW       => [],  // use Plan ophaling form instead
            Order::STATE_BEVESTIGD   => [Order::STATE_OPGEHAALD],
            Order::STATE_OPGEHAALD   => [Order::STATE_VERNIETIGD],
            Order::STATE_VERNIETIGD  => [Order::STATE_AFGESLOTEN],
            Order::STATE_AFGESLOTEN  => [],
            default                  => [],
        };
    }
}
