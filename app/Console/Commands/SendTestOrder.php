<?php

namespace App\Console\Commands;

use App\Mail\BonSigned;
use App\Mail\CertificateIssued;
use App\Mail\InvoiceSent;
use App\Mail\OrderCreated;
use App\Mail\PickupConfirmed;
use App\Mail\PickupFinalized;
use App\Mail\PickupPlannedByCustomer;
use App\Mail\ReviewRequested;
use App\Models\Bon;
use App\Models\Certificate;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Seal;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * End-to-end smoke test of the order pipeline.
 *
 * Creates a realistic test order for the given e-mail and (optionally) walks it
 * all the way through pickup -> destruction -> invoice, sending every customer
 * e-mail with its localized PDF attachment. Records are tagged [TEST] and use a
 * dedicated test customer so they are easy to spot and remove afterwards.
 *
 *   php artisan desnipperaar:test-order
 *   php artisan desnipperaar:test-order info@itomoti.com --full --locale=fr
 */
class SendTestOrder extends Command
{
    protected $signature = 'desnipperaar:test-order
        {email=info@itomoti.com : Recipient e-mail address}
        {--locale=nl : Customer locale (nl, en, fr, es)}
        {--full : Run the whole lifecycle: order, signed bon, certificate and invoice}
        {--reschedule : Plan een moment en verzet het daarna, zoals de klant dat op de planpagina doet}
        {--boxes=4 : Number of boxes}
        {--containers=1 : Number of 240 L roll containers}
        {--pickup=free : Pickup speed the customer picked: free, sooner or spoed}
        {--km=5 : Road distance to the customer in km; drives the pickup cost and the free-region wording}
        {--media= : Data carriers as key:qty pairs, e.g. hdd:120,usb:600,phone:30 (default hdd:1,usb:2). Use high quantities to exercise the volume staffel.}
        {--pickup-at= : Afwijkend ophaaladres als straat, postcode, plaats. Leeg betekent ophalen bij de klant zelf.}';

    protected $description = 'Create a test order (optionally the full pipeline) and send the customer e-mails to a chosen address.';

    public function handle(): int
    {
        $email  = (string) $this->argument('email');
        $locale = strtolower((string) $this->option('locale'));
        $full   = (bool) $this->option('full');
        $reschedule = (bool) $this->option('reschedule');
        $boxes  = (int) $this->option('boxes');
        $cntrs  = (int) $this->option('containers');
        $choice = strtolower((string) $this->option('pickup'));
        $km     = (int) $this->option('km');

        // Afwijkend ophaaladres, als drie stukken gescheiden door komma's. Leeg
        // laten geeft de gewone bestelling, waarbij het klantadres ook het
        // ophaaladres is.
        $ophaalAt = array_map('trim', array_filter(explode(',', (string) $this->option('pickup-at')), 'strlen'));
        if ($ophaalAt !== [] && count($ophaalAt) !== 3) {
            $this->error('--pickup-at verwacht straat, postcode, plaats. Bijvoorbeeld: --pickup-at="Plein 17, 2511CS, Den Haag"');
            return self::FAILURE;
        }

        if (! in_array($locale, ['nl', 'en', 'fr', 'es'], true)) {
            $this->error("Invalid locale '{$locale}'. Use one of: nl, en, fr, es.");
            return self::FAILURE;
        }

        if (! in_array($choice, ['free', 'sooner', 'spoed'], true)) {
            $this->error("Invalid --pickup '{$choice}'. Use one of: free, sooner, spoed.");
            return self::FAILURE;
        }

        // Dezelfde rekensom als de bestelpagina, via Pricing, zodat een test niet
        // stiekem een ander bedrag oplevert dan een echte bestelling. De
        // grondslag volgt verderop uit de testregels, dus de ophaalkosten staan
        // hier nog niet vast.

        $this->info("Creating test order for {$email} (locale={$locale}, pickup={$choice} @ {$km} km, full=" . ($full ? 'yes' : 'no') . ')');
        if ($ophaalAt !== []) {
            $this->info('Afwijkend ophaaladres: ' . implode(', ', $ophaalAt));
        }

        $sender = User::orderBy('id')->first();

        // --media=hdd:120,usb:600 lets a test exercise the volume staffel, which the
        // default single-unit quantities never reach.
        $media = ['hdd' => 1, 'usb' => 2];
        if ($raw = trim((string) $this->option('media'))) {
            $media = [];
            foreach (explode(',', $raw) as $pair) {
                [$k, $q] = array_pad(explode(':', trim($pair), 2), 2, null);
                $k = strtolower(trim((string) $k));
                if (! isset(\App\Support\Pricing::mediaTiers()[$k]) || (int) $q <= 0) {
                    $this->error("Invalid --media entry '{$pair}'. Use key:qty with a known carrier, e.g. hdd:120.");
                    return self::FAILURE;
                }
                $media[$k] = (int) $q;
            }
        }

        // 1034DN sits inside the Amsterdam pilot postcode range. Use the same helper
        // as the real order flow so a disabled pilot (pilot.enabled=false) is honoured
        // and the test invoice matches what a real order would be charged.
        $postcode = '1034DN';
        $pilot    = \App\Support\Pricing::isPilotPostcode($postcode);

        // Fake, clearly-marked numbers that do NOT match the real "PREFIX-YEAR-%"
        // pattern, so production order/bon/certificate/invoice sequences are never
        // advanced by a test run.
        $token = now()->format('ymd-His') . '-' . strtoupper(bin2hex(random_bytes(2)));

        $customer = Customer::updateOrCreate(
            ['email' => $email],
            [
                'name'      => 'Test Bestelling',
                'company'   => 'Itomoti (TEST)',
                'phone'     => '+31 6 1022 9965',
                'address'   => 'Teststraat 1',
                'postcode'  => $postcode,
                'city'      => 'Amsterdam',
                'reference' => 'TEST',
                'locale'    => $locale,
                'notes'     => '[TEST] Automated test customer — desnipperaar:test-order',
            ],
        );

        // Nu de regels vaststaan kan de grondslag berekend worden, en daarmee de
        // ophaalkosten. Zelfde volgorde als de echte intake in OrderController.
        $goodsSubtotal = (float) \App\Support\Pricing::snapshot(
            $boxes,
            $cntrs,
            $media,
            $pilot,
            false,
            0.0,
            0.0,
        )['subtotal'];

        $pickupCost    = \App\Support\Pricing::pickupCost($km, $choice !== 'free', $goodsSubtotal, $boxes);
        $pickupRushFee = \App\Support\Pricing::pickupRushFee($choice === 'spoed');

        $order = Order::create([
            'order_number'       => "TEST-O-{$token}",
            'type'               => Order::TYPE_DIRECT,
            'customer_id'        => $customer->id,
            'created_by_user_id' => $sender?->id,
            'customer_name'      => $customer->name,
            'customer_email'     => $email,
            'customer_phone'     => $customer->phone,
            'customer_address'   => $customer->address,
            'customer_postcode'  => $customer->postcode,
            'customer_city'      => $customer->city,
            'customer_reference' => $customer->reference,
            'locale'             => $locale,
            'delivery_mode'      => Bon::MODE_OPHAAL,
            'box_count'          => $boxes,
            'container_count'    => $cntrs,
            'media_items'        => $media,
            'pickup_date'        => now()->addDay()->toDateString(),
            'pickup_window'      => 'ochtend',
            'notes'              => '[TEST ORDER] Generated by desnipperaar:test-order',
            'state'              => Order::STATE_NIEUW,
            'pilot'              => $pilot,
            'first_box_free'     => false,
            'pickup_choice'      => $choice,
            'pickup_km'          => $km,
            'pickup_cost'        => $pickupCost,
            'pickup_rush_fee'    => $pickupRushFee > 0 ? $pickupRushFee : null,
            'pickup_address'     => $ophaalAt[0] ?? null,
            'pickup_postcode'    => $ophaalAt[1] ?? null,
            'pickup_city'        => $ophaalAt[2] ?? null,
        ]);

        $rows = [];
        $rows[] = ['Order', $order->order_number, $this->mail($email, fn () => new OrderCreated($order, $sender))];

        if ($full) {
            $bon = Bon::create([
                'bon_number'           => "TEST-P-{$token}",
                'order_id'             => $order->id,
                'driver_name_snapshot' => 'Test Chauffeur',
                'driver_license_last4' => '1234',
                'mode'                 => Bon::MODE_OPHAAL,
                'actual_boxes'         => $boxes,
                'actual_containers'    => $cntrs,
                'actual_media'         => $media,
                'picked_up_at'         => now(),
                'weight_kg'            => 47.5,
                'notes'                => '[TEST] Automated pickup',
            ]);

            foreach ([["TEST-SEAL-{$token}-1", 'rolcontainer_240'], ["TEST-SEAL-{$token}-2", 'doos']] as [$sn, $type]) {
                Seal::create([
                    'bon_id'         => $bon->id,
                    'seal_number'    => $sn,
                    'container_type' => $type,
                ]);
            }
            $bon->load('seals');
            $order->update(['state' => Order::STATE_OPGEHAALD]);
            $rows[] = ['Bon (pickup)', $bon->bon_number, $this->mail($email, fn () => new BonSigned($bon, $sender))];

            $certificate = Certificate::create([
                'certificate_number'  => "TEST-C-{$token}",
                'order_id'            => $order->id,
                'destroyed_at'        => now(),
                'weight_kg_final'     => 47.5,
                'destruction_method'  => 'DIN 66399 P-5',
                'operator_name'       => 'Test Operator',
            ]);
            $order->update(['state' => Order::STATE_VERNIETIGD]);
            $rows[] = ['Certificate', $certificate->certificate_number, $this->mail($email, fn () => new CertificateIssued($certificate, $sender))];

            // fromBon() assigns a real F-number internally; overwrite it with a fake
            // one so the real invoice sequence is not consumed. Done before the e-mail
            // so the PDF shows the fake number.
            $invoice = Invoice::fromBon($bon);
            $invoice->update(['invoice_number' => "TEST-F-{$token}"]);
            $order->update(['state' => Order::STATE_AFGESLOTEN]);
            $rows[] = ['Invoice', $invoice->invoice_number, $this->mail($email, fn () => new InvoiceSent($invoice, $sender))];

            // Sluit de reeks af zoals hij in het echt afloopt: de klus is klaar en
            // de factuur is de deur uit, dus dan pas vragen wij om een review.
            $rows[] = ['Review request', $order->order_number, $this->mail($email, fn () => new ReviewRequested($order->fresh(), $sender))];
        }

        if ($reschedule) {
            // De klant plant en verzet zijn moment tegenwoordig zelf op de
            // planpagina, dus wat er te testen valt is tweemaal dezelfde
            // bevestiging: eerst het gekozen moment, dan het verzette.
            $order->update([
                'state'         => Order::STATE_BEVESTIGD,
                'pickup_date'   => now()->addDays(3)->toDateString(),
                'pickup_window' => '10:00-11:00',
                'public_token'  => bin2hex(random_bytes(20)),
            ]);
            $rows[] = ['Pickup confirmed', $order->order_number, $this->mail($email, fn () => new PickupConfirmed($order->fresh()->load('customer'), $sender))];

            $previous = $order->pickup_date->format('d-m-Y').' '.$order->pickup_window;
            $order->update([
                'pickup_date'                   => now()->addDays(7)->toDateString(),
                'pickup_window'                 => '13:00-14:00',
                'pickup_planned_by_customer_at' => now(),
            ]);
            $fresh = $order->fresh()->load('customer');
            $rows[] = ['Pickup moved', $order->order_number, $this->mail($email, fn () => new PickupConfirmed($fresh, $sender, $previous))];
            $rows[] = ['Moved (admin notif)', $order->order_number, $this->mail($email, fn () => new PickupPlannedByCustomer($fresh, $previous))];
            // Wat de klant krijgt na "Ja, dit schikt" in de ophaalmail.
            $rows[] = ['Pickup finalized', $order->order_number, $this->mail($email, fn () => new PickupFinalized($fresh))];
        }

        $this->newLine();
        $this->table(['Document', 'Number', 'E-mail'], $rows);
        $this->newLine();
        $this->info('Done. Records are tagged [TEST]; remove with:');
        $this->line("  php artisan tinker --execute='\\App\\Models\\Order::where(\"customer_email\",\"{$email}\")->each(fn(\$o)=>\$o->delete());'");

        return self::SUCCESS;
    }

    /** Send a mailable and return a short status string for the summary table. */
    private function mail(string $email, \Closure $make): string
    {
        try {
            Mail::to($email)->send($make());
            return '✓ sent';
        } catch (\Throwable $e) {
            report($e);
            return '✗ ' . $e->getMessage();
        }
    }
}
