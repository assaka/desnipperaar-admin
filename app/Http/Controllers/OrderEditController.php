<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Support\Pricing;
use Illuminate\Http\Request;

/**
 * Adres en inhoud van een bestaande order bijwerken.
 *
 * Tot nu toe kon een order na het aanmaken niet meer worden aangepast: een
 * verkeerd doorgegeven postcode of een klant die belt dat het toch zes dozen
 * zijn, betekende een nieuwe order aanmaken.
 *
 * Twee dingen bewegen mee met het adres, omdat ze eruit volgen:
 *  - de pilotkorting hangt aan de postcode, dus die wordt opnieuw bepaald;
 *  - lat/lon en geocoded_at worden gewist, zodat de planning het nieuwe adres
 *    opzoekt. Geocoder::forOrder() gaat er expliciet van uit dat de orderpagina
 *    dat doet zodra het adres wijzigt.
 *
 * Wat bewust niet meebeweegt: pickup_cost en pickup_km. Die komen uit de
 * afstandsberekening op de publieke server en zijn met de klant afgesproken;
 * die stilletjes herrekenen zou de prijs veranderen zonder dat iemand het ziet.
 * Bij een gewijzigde postcode wordt er daarom op gewezen.
 */
class OrderEditController extends Controller
{
    public function update(Request $request, Order $order)
    {
        // De knop is er dan niet, maar de route moet het zelf ook weigeren.
        if ($order->isCanceled()) {
            return back()->withErrors([
                'box_count' => "Order {$order->order_number} is geannuleerd. Er valt niets meer bij te werken, "
                    .'maak een nieuwe order aan als het toch doorgaat.',
            ]);
        }

        if ($order->hasPaidInvoice()) {
            return back()->withErrors([
                'box_count' => "Order {$order->order_number} heeft een betaalde factuur en staat daarmee vast. "
                    .'Moet er iets terug of bij, boek dat via een creditfactuur.',
            ]);
        }

        $rules = [
            'customer_name'     => 'required|string|max:150',
            'customer_email'    => 'required|email|max:190',
            'customer_phone'    => 'nullable|string|max:40',
            'customer_address'  => 'required|string|max:200',
            'customer_postcode' => 'required|string|max:12',
            'customer_city'     => 'required|string|max:100',
            // Het ophaaladres. Leeg betekent ophalen bij de klant zelf, dus alle
            // drie nullable. Een offerte kan hier één regel vrije tekst zonder
            // postcode hebben staan; die mag blijven zoals hij is.
            'pickup_address'    => 'nullable|string|max:200',
            'pickup_postcode'   => 'nullable|string|max:12',
            'pickup_city'       => 'nullable|string|max:100',
            'box_count'         => 'required|integer|min:0|max:500',
            'container_count'   => 'required|integer|min:0|max:50',
            'media'             => 'nullable|array',
            'notify'            => 'nullable|boolean',
        ];
        foreach (array_keys(Pricing::mediaTiers()) as $key) {
            $rules["media.$key"] = 'nullable|integer|min:0|max:10000';
        }
        $data = $request->validate($rules);

        // Alleen dragers met een aantal bewaren, zodat er geen rij met 0 in de
        // factuurregels of de mail opduikt.
        $media = [];
        foreach (array_keys(Pricing::mediaTiers()) as $key) {
            $qty = (int) ($data['media'][$key] ?? 0);
            if ($qty > 0) {
                $media[$key] = $qty;
            }
        }

        // Een offerte op maat kan zijn inhoud alleen in de offerteregels hebben
        // ("40 archiefdozen ... 300,-") met nul dozen in de tellers. Die mag
        // gewoon bewerkt worden, anders is ook het adres niet aan te passen.
        $heeftOfferteRegels = ! empty($order->quote_lines);

        if (! $heeftOfferteRegels && $data['box_count'] < 1 && $data['container_count'] < 1 && $media === []) {
            return back()->withErrors([
                'box_count' => 'Een order zonder dozen, containers en dragers heeft niets om op te halen.',
            ])->withInput();
        }

        $attributes = [
            'customer_name'     => $data['customer_name'],
            'customer_email'    => $data['customer_email'],
            'customer_phone'    => $data['customer_phone'] ?? null,
            'customer_address'  => $data['customer_address'],
            'customer_postcode' => $data['customer_postcode'],
            'customer_city'     => $data['customer_city'],
            'pickup_address'    => ($data['pickup_address']  ?? null) ?: null,
            'pickup_postcode'   => ($data['pickup_postcode'] ?? null) ?: null,
            'pickup_city'       => ($data['pickup_city']     ?? null) ?: null,
            'box_count'         => $data['box_count'],
            'container_count'   => $data['container_count'],
            'media_items'       => $media,
        ];

        // Verhuist het punt waar de wagen heen rijdt? Dat is de postcode van het
        // ophaaladres, en zolang dat er niet apart staat is dat die van de klant.
        // Het nieuwe punt wordt op een kopie bepaald, zodat dezelfde regel uit
        // Order::pickupLocation() geldt en hier geen tweede versie van komt.
        $oldPostcode = preg_replace('/\s+/', '', (string) $order->pickupLocation()['postcode']);
        $newPostcode = preg_replace('/\s+/', '', (string) (clone $order)->forceFill($attributes)->pickupLocation()['postcode']);
        $moved       = strcasecmp($oldPostcode, $newPostcode) !== 0;

        // De pilotkorting hangt aan de klant en niet aan de rit, dus die kijkt
        // naar het klantadres, ook als er apart opgehaald wordt.
        $customerMoved = strcasecmp(
            preg_replace('/\s+/', '', (string) $order->customer_postcode),
            preg_replace('/\s+/', '', $data['customer_postcode']),
        ) !== 0;

        $notes = [];

        if ($customerMoved) {
            $pilot = Pricing::isPilotPostcode($data['customer_postcode']);
            if ((bool) $order->pilot !== $pilot) {
                $attributes['pilot'] = $pilot;
                $notes[] = $pilot
                    ? 'postcode valt nu in de Amsterdam-pilot, de pilotkorting staat aan'
                    : 'postcode valt buiten de Amsterdam-pilot, de pilotkorting staat uit';
            }
        }

        if ($moved) {
            // Opnieuw opzoeken op het nieuwe adres.
            $attributes['lat']         = null;
            $attributes['lon']         = null;
            $attributes['geocoded_at'] = null;

            if ((float) ($order->pickup_cost ?? 0) > 0) {
                $notes[] = 'let op: de ophaalkosten van € '
                    .number_format((float) $order->pickup_cost, 2, ',', '.')
                    .' zijn nog van het oude adres en worden niet automatisch herrekend';
            }
        }

        // Een geaccepteerde offerte rekent met zijn eigen regels en niet met
        // box_count. Zonder dit bleef de orderpagina, bon en factuur op het oude
        // aantal dozen staan nadat hier een ander aantal was ingevuld.
        if ($heeftOfferteRegels
            && ((int) $data['box_count'] !== (int) $order->box_count
                || (int) $data['container_count'] !== (int) $order->container_count)) {
            $synced = $this->syncQuoteLineCounts($order, (int) $data['box_count'], (int) $data['container_count']);
            if ($synced !== null) {
                $attributes['quote_lines']            = $synced;
                $attributes['quoted_amount_excl_btw'] = round(array_sum(array_map(
                    fn ($l) => empty($l['optional']) ? (float) ($l['subtotal'] ?? 0) : 0, $synced
                )), 2);
                $notes[] = 'de offerteregels zijn aangepast aan het nieuwe aantal, nieuw bedrag € '
                    .number_format($attributes['quoted_amount_excl_btw'], 2, ',', '.').' excl. btw';
            } else {
                $notes[] = 'let op: deze order rekent met vrije offerteregels, het bedrag is niet aangepast aan het nieuwe aantal';
            }
        }

        $order->update($attributes);

        // Staat er een korting op, dan is de grondslag mogelijk veranderd. Het
        // bedrag blijft staan zoals het is toegezegd; alleen de factuurregels
        // worden opnieuw gezet zodat de factuur bij de nieuwe inhoud past.
        foreach ($order->invoices()->get() as $invoice) {
            if ($invoice->isCreditNote()
                || !in_array($invoice->status, [\App\Models\Invoice::STATUS_DRAFT, \App\Models\Invoice::STATUS_SENT], true)) {
                continue;
            }
            $invoice->setRelation('order', $order);
            $invoice->syncCouponLine();
        }

        if ($order->isPickedUp()) {
            $notes[] = 'deze order is al opgehaald, de factuur volgt de aantallen van de bon en niet deze';
        }

        // Was er al iets dat de klant niet weet, bijvoorbeeld een kortingscode die
        // los van dit formulier is toegekend, dan is er ook zonder wijziging hier
        // reden om te mailen.
        $changed  = $order->wasChanged();
        $wasStale = (bool) $order->confirmation_stale;

        if ($changed) {
            $order->update(['confirmation_stale' => true]);
        }

        // Een offerte heeft geen orderbevestiging: OrderCreated zou de klant een
        // bestelling melden die er nog niet is. De klant ziet het nieuwe adres
        // via de offertelink, dus daar hoort de offerte opnieuw versturen bij.
        if ($order->type === Order::TYPE_QUOTE) {
            if ($changed) {
                $notes[] = 'dit is een offerte, er is geen bevestiging gestuurd. De offertelink toont de nieuwe gegevens meteen, verstuur de offerte opnieuw als de klant het moet weten';
            }
        } elseif ($request->boolean('notify')) {
            if (! $changed && ! $wasStale) {
                $notes[] = 'er was niets nieuws voor de klant, dus er is geen bevestiging gestuurd';
            } elseif ($this->sendConfirmation($order)) {
                $notes[] = 'bijgewerkte bevestiging gestuurd naar '.$order->customer_email;
            } else {
                $notes[] = 'de bevestiging kon niet worden verstuurd, probeer het opnieuw';
            }
        } elseif ($changed || $wasStale) {
            $notes[] = 'de klant heeft nog de oude gegevens, stuur de bevestiging zo nodig na';
        }

        return back()->with('status', 'Order '.$order->order_number
            .($changed ? ' bijgewerkt.' : ' ongewijzigd.')
            .($notes ? ' '.ucfirst(implode('. ', $notes)).'.' : ''));
    }

    /**
     * Zet de standaard doos- en containerregels in de offerteregels op de nieuwe
     * aantallen. De eenheidsprijzen blijven die van de offerte, alleen het aantal
     * verandert; andere regels (ophaalkosten, vrije tekst) blijven staan.
     * Null als de offerte geen standaardregels voor dozen of containers heeft:
     * dan is niet te zeggen welke regel het aantal draagt.
     */
    private function syncQuoteLineCounts(Order $order, int $boxes, int $containers): ?array
    {
        $boxLabels       = ['Kennismaking — eerste doos', 'Daarna eerste doos', 'Eerste doos', 'Volgende dozen'];
        $containerLabels = ['Eerste rolcontainer 240 L', 'Volgende rolcontainers'];
        $standard        = array_merge($boxLabels, $containerLabels);

        $lines = array_values($order->quote_lines);
        $has   = fn (array $labels) => collect($lines)->contains(fn ($l) => in_array($l['label'] ?? '', $labels, true));

        // Alleen bijwerken wat de offerte zelf als standaardregel heeft, en een
        // teller die verandert terwijl er geen standaardregel voor is: dan niet.
        if (($boxes !== (int) $order->box_count && ! $has($boxLabels) && $order->box_count > 0)
            || ($containers !== (int) $order->container_count && ! $has($containerLabels) && $order->container_count > 0)
            || (! $has($standard))) {
            return null;
        }

        // De afgesproken eenheidsprijs per label; ontbreekt hij, dan de prijs van nu.
        $agreed = [];
        foreach ($lines as $l) {
            if (in_array($l['label'] ?? '', $standard, true)) {
                $agreed[$l['label']] = (float) ($l['unit'] ?? 0);
            }
        }

        $fresh = [];
        foreach (Pricing::quote($boxes, $containers, (bool) $order->pilot, (bool) $order->first_box_free)['lines'] as $l) {
            $unit    = $agreed[$l['label']] ?? (float) $l['unit'];
            $fresh[] = [
                'label'    => $l['label'],
                'qty'      => $l['qty'],
                'unit'     => $unit,
                'subtotal' => round($unit * $l['qty'], 2),
            ];
        }

        // De nieuwe standaardregels komen op de plek van de eerste oude.
        $first = collect($lines)->search(fn ($l) => in_array($l['label'] ?? '', $standard, true));
        $rest  = array_values(array_filter($lines, fn ($l) => ! in_array($l['label'] ?? '', $standard, true)));
        array_splice($rest, $first, 0, $fresh);

        return $rest;
    }

    /** De bevestiging nasturen zonder verder iets te wijzigen. */
    public function resendConfirmation(Order $order)
    {
        if ($this->sendConfirmation($order)) {
            return back()->with('status', 'Bevestiging van '.$order->order_number
                .' opnieuw gestuurd naar '.$order->customer_email.'.');
        }

        return back()->withErrors(['notify' => 'De bevestiging kon niet worden verstuurd.']);
    }

    /**
     * Stuur de bevestiging en zet de vlag om.
     *
     * De vlag gaat alleen uit als de mail er echt uit is: mislukt hij, dan moet de
     * orderpagina blijven zeggen dat de klant nog iets te horen heeft.
     */
    private function sendConfirmation(Order $order): bool
    {
        try {
            \Illuminate\Support\Facades\Mail::to($order->customer_email)
                ->send(new \App\Mail\OrderCreated($order->fresh()));
        } catch (\Throwable $e) {
            report($e);
            return false;
        }

        $order->update(['confirmation_stale' => false]);

        return true;
    }
}
