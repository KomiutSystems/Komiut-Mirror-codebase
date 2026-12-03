<?php

namespace App\Http\Controllers\APIs;

use App\Brands\Brand;
use App\Brands\BusBrand;
use App\Enums\BookingCancellationReason;
use App\Enums\PaymentMethod;
use App\Events\BookingCancelled;
use App\Http\Controllers\Controller;
use App\Jobs\PollCoopStkPush;
use App\Jobs\PollNcbaStkPush;
use App\Jobs\SendFCMJob;
use App\Models\Booking;
use App\Models\MpesaBookingCallback;
use App\Models\MpesaQrcodePayment;
use App\Models\MpesaStkCallback;
use App\Models\QrcodePayment;
use App\Models\Vehicle;
use App\Services\Booking\BookingCancellation;
use App\Services\CarbonCredits\CarbonCreditService;
use App\Services\Coop\CoopStkClient;
use App\Services\Coop\CoopStkSettlement;
use App\Services\Loyalty\LoyaltyService;
use App\Services\Mpesa\MpesaCredentialResolver;
use App\Services\Mpesa\StandInReceipt;
use App\Services\Ncba\NcbaStkClient;
use App\Services\Payments\QrStickerResolver;
use App\Services\Super\Money\PaymentReconciliationAlerter;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

class MpesaPaymentsController extends Controller
{
    protected $BusinessShortCode;

    protected $passkey;

    protected $consumer_key;

    protected $consumer_secret;

    protected $till;

    protected $paymentMode;

    protected $url = '';

    /** null for Safaricom's own STK push; otherwise the bank whose API raises the prompt (MpesaStkCallback::PROVIDER_*). */
    protected ?string $provider = null;

    /** The bus being paid, when its bank raises the prompt and needs to be told which bus it is. */
    protected ?Vehicle $bankVehicle = null;

    /**
     * Daraja's timestamp format.
     *
     * YmdHis — NOT YmdHms. `m` is the MONTH, so the old format put the month
     * where the minutes belong: 14:37 on a day in August serialised as 14:08.
     */
    private function stkTimestamp(): string
    {
        return Carbon::rawParse('now')->format('YmdHis');
    }

    /**
     * The STK password: base64(shortcode + passkey + timestamp).
     *
     * The timestamp is a PARAMETER, deliberately. This used to read the clock
     * itself while the caller read it a second time for the `Timestamp` field
     * sent alongside — two separate now() calls microseconds apart. Cross a
     * second boundary between them and the password encodes a timestamp that is
     * not the one Daraja was given, so Daraja rejects the push with "Invalid
     * Password". Intermittent, timing-dependent, and indistinguishable from a
     * bad passkey. Threading ONE timestamp through both makes it impossible.
     *
     * DarajaClient::stkQuery has always done it this way; this brings the push
     * side into line with it.
     */
    public function lipaNaMpesaPassword(string $timestamp)
    {
        return base64_encode(intval($this->BusinessShortCode).$this->passkey.$timestamp);
    }

    public function customerMpesaSTKPush(Request $request)
    {
        // `amount` is accepted for backward compatibility but IGNORED — the charge
        // is the booking's server-set fare, never a client-supplied number.
        $validator = Validator::make($request->all(), [
            'phone' => 'string|min:9|max:12|required',
            'amount' => 'integer|nullable',
            'booking_id' => 'required|min:1|integer',
        ]);
        // Accept +254…, 254…, 07…, or 7… — Daraja needs the 2547XXXXXXXX form.
        // Falls back to the old best-effort only if the number is unrecognisable,
        // in which case the validator/Daraja rejects it downstream.
        $phone = Phone::msisdn($request->phone) ?? '254'.intval($request->phone);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->messages()], 400);
        }
        $booking = Booking::with('queue.vehicle', 'queue.queue_status', 'from:id,name', 'to:id,name')->where('id', $request->booking_id)->first();

        if ($booking === null) {
            // 404, not 401. This endpoint's failures all used to be 401, and the
            // app reads 401 as "your session ended" -- so a passenger whose push
            // could not start was also signed out, and the access log shows the
            // handset re-authenticating one second after each failure.
            return response()->json(['error' => 'Invalid booking id'], 404);
        }

        // Whose booking is this? Asked BEFORE the payment settings are resolved,
        // so the answer cannot depend on how the vehicle happens to be
        // configured. Asked after, an unconfigured till returned 401 "invalid
        // keys" to a stranger poking at someone else's booking -- refusing by
        // accident, and telling them about the vehicle instead of about their
        // own standing.
        //
        // Authenticating the route stops the internet firing PIN prompts at
        // strangers; this stops one PASSENGER doing it to another. booking_id is
        // sequential, so without it any signed-in account could walk the ids and
        // prompt every payer on the platform.
        //
        // Staff pass: a conductor takes payment for a passenger standing in
        // front of them, and the booking they created carries the passenger as
        // user_id. Same rule and wording as BookingsAPIController's cancel path.
        $isStaff = auth()->user()->can('Edit Passengers');
        $isOwner = (int) $booking->user_id === (int) auth()->id()
            || (int) $booking->created_by === (int) auth()->id();

        if (! $isStaff && ! $isOwner) {
            return response()->json(['error' => 'This booking is not yours.'], 403);
        }

        // Already settled. Re-pushing would charge twice for one seat.
        if ((bool) $booking->paid) {
            return response()->json(['error' => 'This booking is already paid.'], 422);
        }

        // Cancelled, or on a trip that has ended: there is no ride to pay for,
        // and money that lands on a dead booking has nobody left to no-show it.
        if (! (bool) $booking->status) {
            return response()->json(['error' => 'This booking is no longer active. Please book again.'], 422);
        }
        if (BookingCancellation::isTripOver($booking->queue)) {
            return response()->json(['error' => 'This trip has ended. Please book another.'], 422);
        }

        $vehicle = $booking->queue?->vehicle;
        if ($vehicle === null) {
            return response()->json(['error' => 'This booking has no vehicle to pay.'], 422);
        }
        // As on the QR path: a booking on the other brand's bus is paid and
        // settled as that bus's brand -- callback route, pollers and all.
        BusBrand::adopt($vehicle);

        if (($refused = $this->configureFor($vehicle)) !== null) {
            return $refused;
        }

        // Charge the fare the server set on the booking, not the client's
        // number. bookings.amount is the whole fare -- per-seat x seats.
        $chargeAmount = (int) round((float) $booking->amount);
        if ($chargeAmount <= 0) {
            return response()->json(['error' => 'This booking has no fare to charge.'], 422);
        }

        // ONE OPEN PROMPT PER BOOKING. A prompt lives on the handset for up to
        // two minutes; an app that gives up sooner and lets the passenger tap
        // "try again" started a SECOND real prompt while the first could still
        // be paid -- and both could go through. While a push on this booking
        // is still unanswered, this returns THAT push instead of raising one.
        if (($open = $this->openPush(MpesaStkCallback::where('booking_id', $booking->id), $this->whatIsBeingPaid($booking))) !== null) {
            return $open;
        }

        if ($this->provider === MpesaStkCallback::PROVIDER_NCBA) {
            return $this->pushThroughNcba(['booking_id' => $booking->id], $phone, $chargeAmount, $this->whatIsBeingPaid($booking));
        }
        if ($this->provider === MpesaStkCallback::PROVIDER_COOP) {
            return $this->pushThroughCoop(['booking_id' => $booking->id], $phone, $chargeAmount, $this->whatIsBeingPaid($booking));
        }

        $token = $this->generateAccessToken();
        if ($token == '') {
            return $this->darajaUnavailable();
        }

        // Unguessable per-payment nonce. The callback is keyed by this, never
        // by the booking id, so a forged callback cannot target a booking.
        $callbackNonce = bin2hex(random_bytes(32));

        // One clock read, used for BOTH the password and the Timestamp field.
        $stkTimestamp = $this->stkTimestamp();

        $curl_post_data = [
            'BusinessShortCode' => intval($this->BusinessShortCode),
            'Password' => $this->lipaNaMpesaPassword($stkTimestamp),
            'Timestamp' => $stkTimestamp,
            'TransactionType' => $this->paymentMode, // 'CustomerPayBillOnline' : 'CustomerBuyGoodsOnline',
            'Amount' => $chargeAmount,
            'PartyA' => intval($phone),
            'PartyB' => intval($this->paymentMode == 'CustomerPayBillOnline' ? $this->BusinessShortCode : $this->till),
            'PhoneNumber' => intval($phone),
            'CallBackURL' => url('/').'/api/'.app(Brand::class)->key.'/stk/push/response/'.$callbackNonce,
            'AccountReference' => ''.$request->booking_id,
            'TransactionDesc' => 'Online Booking',
        ];
        // NEVER log $curl_post_data whole. `Password` is
        // base64(shortcode + passkey + timestamp), and this same array carries
        // BusinessShortCode and Timestamp in clear — so a full dump lets anyone
        // with log access decode it, strip both known ends, and recover the raw
        // passkey. `PhoneNumber`/`PartyA` are customer PII for the same reason.
        \Log::info('stk push initiated', [
            'shortcode' => $curl_post_data['BusinessShortCode'],
            'amount' => $curl_post_data['Amount'],
            'reference' => $curl_post_data['AccountReference'],
            'nonce' => substr($callbackNonce, 0, 8).'…',
        ]);
        $response = $this->pushToDaraja($curl_post_data, $token);

        $mpesaStkCallback = new MpesaStkCallback;
        $mpesaStkCallback->booking_id = $request->booking_id;
        $mpesaStkCallback->callback_nonce = $callbackNonce;
        // Indexed so the app can poll status/cancel by CheckoutRequestID.
        $mpesaStkCallback->checkout_request_id = $response['CheckoutRequestID'] ?? null;
        $mpesaStkCallback->callback = json_encode($response);
        $mpesaStkCallback->save();

        return $this->pushOutcome($response, $this->whatIsBeingPaid($booking));
    }

    /**
     * What this prompt is for, from the SERVER's record of the booking -- so
     * the app can show "KES 300 · 2 seats · KDN 458N · CBD to Thika" beside
     * "enter your PIN". The push never trusted the client's amount; now the
     * client can see the server's. If the app's own state drifted (the user
     * changed bus or seats and the app kept an old booking id), the passenger
     * sees the difference before the PIN, not on the receipt.
     *
     * @return array<string, mixed>
     */
    private function whatIsBeingPaid(Booking $booking): array
    {
        $vehicle = $booking->queue?->vehicle;

        return ['booking' => [
            'id' => (int) $booking->id,
            'amount' => (float) $booking->amount,
            'passengers' => (int) $booking->passengers,
            'vehicle' => $vehicle === null ? null : ['id' => (int) $vehicle->id, 'plate' => $vehicle->plate],
            'from' => $booking->from?->name,
            'to' => $booking->to?->name,
        ]];
    }

    /**
     * QR STK push (pay a scanned matatu)
     *
     * Charges the passenger-entered amount to the vehicle's till via M-Pesa STK.
     * Prefer `qr_token` from a scanned QR (tamper-proof); `vehicle_id` is accepted
     * for legacy callers. The amount is client-supplied because fares vary. A
     * lost/delayed callback is recovered by the `payments:reconcile` poller.
     *
     * @group QR-code fare payment
     *
     * @bodyParam qr_token string The signed token from a scanned QR (preferred). Example: eyJ2ZWhpY2xlX2lkIjoxfQ.f3a9...
     * @bodyParam vehicle_id integer required_without:qr_token The vehicle id (legacy). Example: 1
     * @bodyParam amount integer required Amount in KES the passenger pays. Example: 120
     * @bodyParam phone string required 10-digit M-Pesa phone. Example: 0700111222
     */
    public function customerQRCodeSTKPush(Request $request)
    {
        // Prefer a signed QR token: the vehicle identity is tamper-proof, resolved
        // from the HMAC-signed token rather than a client-supplied id.
        if ($request->filled('qr_token')) {
            // The same reading of a sticker as qrcode/resolve: our signed code,
            // or an older one naming the bus by till, plate or link.
            $found = app(QrStickerResolver::class)->resolve((string) $request->qr_token);
            if ($found === null) {
                return response()->json(['error' => 'Invalid or tampered QR code'], 422);
            }
            $request->merge(['vehicle_id' => (int) $found['vehicle']->id]);
        }

        $validator = Validator::make($request->all(), [
            'vehicle_id' => 'required|integer|exists:vehicles,id',
            'amount' => 'integer|required|min:1',
            'phone' => 'required|string|min:9|max:13',
            'seat_id' => 'nullable|integer|exists:seat_arrangements,id',
            'user_id' => 'nullable|integer|exists:users,id',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->messages()], 400);
        }
        // Accept +254…, 254…, 07…, or 7… — Daraja needs the 2547XXXXXXXX form.
        // Falls back to the old best-effort only if the number is unrecognisable,
        // in which case the validator/Daraja rejects it downstream.
        $phone = Phone::msisdn($request->phone) ?? '254'.intval($request->phone);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->messages()], 400);
        }
        // Any brand's bus: the passenger pays the bus they are in from whichever
        // app they have, and the payment then runs as the bus's own brand.
        $vehicle = QrStickerResolver::vehicles()->find($request->vehicle_id);
        if ($vehicle === null) {
            return response()->json(['error' => 'Invalid Vehicle'], 404);
        }
        BusBrand::adopt($vehicle);
        // A switched-off bus is refused at the scan; refused here too, in case
        // the app is paying from a vehicle id it resolved before the switch.
        if (! (bool) $vehicle->status) {
            return response()->json(['error' => 'This QR code is no longer in use. Ask the conductor how to pay.', 'reason' => 'vehicle_inactive'], 410);
        }

        if (($refused = $this->configureFor($vehicle)) !== null) {
            return $refused;
        }

        // ONE OPEN PROMPT PER PASSENGER PER BUS -- see customerMpesaSTKPush.
        // Keyed on the passenger and the bus, not the amount: a mistyped fare
        // is corrected by cancelling the open push (mpesa/stk/cancel), which
        // frees this, not by racing it with a second prompt.
        $openOnThisBus = MpesaStkCallback::whereIn('qrcode_payment_id', function ($q) use ($vehicle) {
            $q->select('id')->from('qrcode_payments')
                ->where('vehicle_id', $vehicle->id)
                ->where('user_id', auth()->id())
                ->where('status', false);
        });
        if (($open = $this->openPush($openOnThisBus)) !== null) {
            return $open;
        }

        // A bank's push carries the bank's own token (NcbaStkClient, CoopStkClient); a Daraja token is only for Daraja.
        if ($this->provider === null) {
            $token = $this->generateAccessToken();
            if ($token == '') {
                return $this->darajaUnavailable();
            }
        }
        $qrcodePayment = new QrcodePayment;
        $qrcodePayment->vehicle_id = $vehicle->id;
        // Owner is the authenticated caller — this is what StkStatusController's
        // ownership check matches on, so without it the passenger's status poll
        // can never find its own QR payment and the payment reads as FAILED even
        // when it succeeds. The route is authenticated (auth:sanctum), so
        // auth()->id() is the passenger; fall back to the (legacy) client-supplied
        // user_id only for any still-unauthenticated caller.
        $qrcodePayment->user_id = auth()->id() ?? $request->user_id;
        $qrcodePayment->seat_arrangement_id = $request->seat_id;
        $qrcodePayment->amount = $request->amount;
        if ($qrcodePayment->save()) {
            if ($this->provider === MpesaStkCallback::PROVIDER_NCBA) {
                return $this->pushThroughNcba(['qrcode_payment_id' => $qrcodePayment->id], $phone, (int) $request->amount);
            }
            if ($this->provider === MpesaStkCallback::PROVIDER_COOP) {
                return $this->pushThroughCoop(['qrcode_payment_id' => $qrcodePayment->id], $phone, (int) $request->amount);
            }

            // Unguessable per-payment nonce - see customerMpesaSTKPush.
            $callbackNonce = bin2hex(random_bytes(32));

            // One clock read, used for BOTH the password and the Timestamp field.
            $stkTimestamp = $this->stkTimestamp();

            $curl_post_data = [
                'BusinessShortCode' => intval($this->BusinessShortCode),
                'Password' => $this->lipaNaMpesaPassword($stkTimestamp),
                'Timestamp' => $stkTimestamp,
                'TransactionType' => $this->paymentMode, // 'CustomerPayBillOnline' : 'CustomerBuyGoodsOnline',
                'Amount' => intval($request->amount),
                'PartyA' => intval($phone),
                'PartyB' => intval($this->paymentMode == 'CustomerPayBillOnline' ? $this->BusinessShortCode : $this->till),
                'PhoneNumber' => intval($phone),
                'CallBackURL' => url('/').'/api/'.app(Brand::class)->key.'/stk/push/response/'.$callbackNonce,
                'AccountReference' => ''.$qrcodePayment->id,
                'TransactionDesc' => 'Online Booking',
            ];
            $response = $this->pushToDaraja($curl_post_data, $token);

            $mpesaStkCallback = new MpesaStkCallback;
            $mpesaStkCallback->qrcode_payment_id = $qrcodePayment->id;
            $mpesaStkCallback->callback_nonce = $callbackNonce;
            $mpesaStkCallback->checkout_request_id = $response['CheckoutRequestID'] ?? null;
            $mpesaStkCallback->callback = json_encode($response);
            $mpesaStkCallback->save();

            return $this->pushOutcome($response);
        } else {
            return response()->json(['error' => 'Unable to proceed with payments'], 500);
        }
    }

    /**
     * Point this request at the merchant a vehicle's payments run on.
     *
     * Returns the refusal to send when the bus cannot take an STK payment, or
     * null when everything needed is in place. 422, never 401: the bus not being
     * set up is a fact about the bus, and the app reads 401 as a sign-out.
     *
     * The lookup is MpesaCredentialResolver's, which reads the settings row
     * without the tenant scope. Read through the relations -- as both push
     * methods did for a year -- a PASSENGER caller got NULL for every vehicle on
     * the platform, because SaccoScope fails closed for anyone without a SACCO.
     * So every STK push from the app answered "No payments found for this
     * sacco", while the same lookup from an unauthenticated shell found the row
     * instantly and made the credentials look healthy. See the resolver for why
     * unscoped is the right reading here.
     */
    /**
     * A payment that landed on a booking whose trip is already over.
     *
     * Two shapes. The booking is still live but its queue is Completed or
     * Cancelled -- possible only through a path the trip-over settlement did
     * not cover -- and it is cancelled and refunded through the same write
     * every other not-boarded booking gets. Or the booking was ALREADY
     * cancelled (the trip-over sweep found it unpaid and had nothing to give
     * back) and the money has arrived since: it is refunded now, on the same
     * idempotent ledger key, and the passenger is told.
     *
     * Returns whether this happened, so the caller can skip telling the crew
     * about a fare on a trip they have finished.
     */
    private function settledBecauseTripIsOver(Booking $booking): bool
    {
        $booking->loadMissing('queue.queue_status');

        if ((bool) $booking->status && ! BookingCancellation::isTripOver($booking->queue)) {
            return false;
        }

        Log::warning('stk callback: payment landed after the trip ended', [
            'booking_id' => (int) $booking->id,
            'queue_id' => $booking->queue_id,
            'was_live' => (bool) $booking->status,
        ]);

        if ((bool) $booking->status) {
            app(BookingCancellation::class)->notBoarded($booking, BookingCancellationReason::TripOver);

            return true;
        }

        try {
            $refund = app(LoyaltyService::class)->refundForBooking($booking->fresh());
        } catch (Throwable $e) {
            report($e);

            return true;
        }

        if ($refund !== null) {
            BookingCancelled::dispatch($booking->fresh(), BookingCancellationReason::TripOver, (float) $refund->value);
        }

        return true;
    }

    private function configureFor(Vehicle $vehicle): ?JsonResponse
    {
        // NCBA's aggregator: the bus collects on NCBA's paybill 880100 with its
        // own till short code as the account number. 880100 is NCBA's, so no
        // Daraja app of ours can push on it -- every such bus answered "not set
        // up" here. NCBA Till STK Push raises the prompt on NCBA's side instead.
        $ncba = app(NcbaStkClient::class);
        if ((string) $vehicle->merchant_short_code === $ncba->paybill() && filled($vehicle->till_number)) {
            if (! $ncba->enabled()) {
                return response()->json(['error' => 'This vehicle is not set up for M-Pesa payments yet.'], 422);
            }

            $this->provider = MpesaStkCallback::PROVIDER_NCBA;
            $this->till = (string) $vehicle->till_number;

            return null;
        }

        $setting = MpesaCredentialResolver::settingFor($vehicle);

        if (
            $setting === null
            || ! $setting->business_short_code || ! $setting->pass_key
            || ! $setting->consumer_key || ! $setting->consumer_secret
        ) {
            // No Daraja keys of ours for this bus. If it collects on a Co-op
            // till, the till is the bank's and the bank raises the prompt
            // (CoopStkClient). Only reached where a Daraja push was impossible
            // anyway, so a bus that pays through Safaricom today is untouched --
            // and not for a till we hold a Daraja app for but no passkey: that
            // till is the SACCO's own, not the bank's.
            $coop = app(CoopStkClient::class);
            if (($setting === null || ! $setting->consumer_key) && $coop->enabled() && $coop->collectsFor($vehicle)) {
                $this->provider = MpesaStkCallback::PROVIDER_COOP;
                $this->bankVehicle = $vehicle;

                return null;
            }

            return response()->json(['error' => 'This vehicle is not set up for M-Pesa payments yet.'], 422);
        }

        $this->BusinessShortCode = $setting->business_short_code;
        $this->passkey = $setting->pass_key;
        $this->consumer_key = $setting->consumer_key;
        $this->consumer_secret = $setting->consumer_secret;
        $this->till = $vehicle->till_number;
        $this->paymentMode = $setting->payment_mode;
        $this->url = $setting->is_live ? 'https://api' : 'https://sandbox';

        return null;
    }

    /**
     * Daraja's answer, with a status that says whether a prompt is on its way.
     *
     * The body is Daraja's own, as both push methods have always returned it --
     * the app reads CheckoutRequestID from it to poll. What changes is the
     * status: a refusal ("Bad Request - Invalid PhoneNumber", an expired token)
     * used to come back 200 with an errorMessage inside, indistinguishable from
     * success to anything not parsing Safaricom's shape.
     *
     * @param  array<string, mixed>|null  $response
     */
    private function pushOutcome(?array $response, array $extra = []): JsonResponse
    {
        // NO ANSWER IS NOT NO PROMPT. A push that timed out on our side may
        // still have been accepted by Safaricom and reach the handset seconds
        // later, payable as usual -- its callback lands on the nonce we saved.
        // "Try again" here used to raise a second, equally payable prompt.
        // openPush() now holds the booking for the prompt's lifetime; this
        // tells the passenger why.
        if ($response === null) {
            return response()->json([
                'error' => self::UNCONFIRMED_MESSAGE,
                'reason' => 'push_unconfirmed',
            ] + $extra, 503);
        }

        $accepted = isset($response['CheckoutRequestID']) && (string) ($response['ResponseCode'] ?? '0') === '0';

        return response()->json($response + $extra, $accepted ? 200 : 502);
    }

    /** How long a prompt can still be answered on the handset after it was raised. */
    private const PROMPT_LIFETIME_SECONDS = 120;

    private const UNCONFIRMED_MESSAGE = 'M-Pesa did not confirm the payment prompt. If it appears on your phone, enter your PIN there. If it does not, try again in two minutes.';

    /**
     * The push that can still be paid on this query's records -- or null when
     * there is none and a new push may go.
     *
     * A push can be paid on the handset until SAFARICOM answers it (the
     * callback sets processed_at) or its lifetime runs out. Nothing the app
     * does shortens that: Daraja has no cancel, and an answer that never
     * reached us is not a prompt that never reached the phone. So two kinds
     * of push used to free the booking too early, each letting "try again"
     * raise a second prompt while the first could still be paid:
     *
     *   - CANCELLED in the app. mpesa/stk/cancel records intent; the prompt
     *     stays on the handset. Answered by Safaricom within seconds once the
     *     passenger dismisses it there, which is what frees the booking.
     *   - UNCONFIRMED: our call to Daraja timed out or got no readable answer
     *     (the stored body is `null`). Safaricom may have accepted it anyway.
     *     A push Daraja REFUSED (an error body, no CheckoutRequestID) sent no
     *     prompt and holds nothing -- the passenger fixes the number and goes.
     *
     * An accepted, uncancelled push is handed back as Daraja's own answer, so
     * the app polls the same CheckoutRequestID it had the first time;
     * `replay: true` says nothing new was raised. The other two are a 503 with
     * the reason: the app keeps the booking on a 5xx and retries the SAME one,
     * where a 4xx would make it start a fresh booking and slip the guard.
     *
     * @param  Builder<MpesaStkCallback>  $pushes
     */
    private function openPush($pushes, array $extra = []): ?JsonResponse
    {
        $open = $pushes
            ->whereNull('processed_at')
            ->where('created_at', '>=', now()->subSeconds(self::PROMPT_LIFETIME_SECONDS))
            ->where(fn ($q) => $q->whereNotNull('checkout_request_id')
                ->orWhereNull('callback')
                ->orWhereIn('callback', ['null', '']))
            ->latest('id')
            ->first();

        if ($open === null) {
            return null;
        }

        if ($open->checkout_request_id === null || $open->cancelled_at !== null) {
            $wait = max(1, self::PROMPT_LIFETIME_SECONDS - (int) $open->created_at->diffInSeconds(now(), true));

            return response()->json([
                'error' => $open->checkout_request_id === null
                    ? self::UNCONFIRMED_MESSAGE
                    : 'Your last M-Pesa prompt can still be paid on your phone. Dismiss it there, or wait for it to expire, then try again.',
                'reason' => $open->checkout_request_id === null ? 'push_unconfirmed' : 'prompt_still_open',
                'retry_after' => $wait,
            ] + $extra, 503)->header('Retry-After', (string) $wait);
        }

        $response = json_decode((string) $open->callback, true);
        if (! is_array($response)) {
            $response = ['CheckoutRequestID' => $open->checkout_request_id, 'ResponseCode' => '0'];
        }

        return response()->json($response + ['replay' => true] + $extra);
    }

    /**
     * Raise the prompt through NCBA Till STK Push, record it, and answer the
     * app in Daraja's shape.
     *
     * The app already speaks Daraja: it reads CheckoutRequestID from the push
     * answer and polls mpesa/stk/status with it. NCBA's TransactionID takes
     * that place, so the app needs no change to pay an NCBA bus. NCBA has no
     * callback; PollNcbaStkPush asks for the outcome while the prompt is live
     * and settles it through applyStkResult, exactly as a Daraja callback is.
     *
     * @param  array{booking_id?: int, qrcode_payment_id?: int}  $owner
     */
    private function pushThroughNcba(array $owner, string $phone, int $amount, array $extra = []): JsonResponse
    {
        $ncba = app(NcbaStkClient::class);
        $answer = $ncba->initiate($phone, $amount, (string) $this->till);

        // Daraja's field names, so pushOutcome, openPush and the app read it
        // unchanged. NCBA's spec shows a refusal only as StatusCode "1" with a
        // null TransactionID and never names the success code, so a
        // TransactionID is what means a prompt went out; the code NCBA sent is
        // kept beside it. Keys are read case-insensitively for the same reason.
        $a = $answer === null ? null : array_change_key_case($answer, CASE_LOWER);
        $transactionId = filled($a['transactionid'] ?? null) ? (string) $a['transactionid'] : null;
        $response = $a === null ? null : array_filter([
            'MerchantRequestID' => $a['referenceid'] ?? null,
            'CheckoutRequestID' => $transactionId,
            'ResponseCode' => $transactionId !== null ? '0' : (string) ($a['statuscode'] ?? '1'),
            'ResponseDescription' => (string) ($a['statusdescription'] ?? ''),
            'CustomerMessage' => (string) ($a['statusdescription'] ?? ''),
            'NcbaStatusCode' => isset($a['statuscode']) ? (string) $a['statuscode'] : null,
            'provider' => MpesaStkCallback::PROVIDER_NCBA,
        ], fn ($v) => $v !== null);

        Log::info('stk push initiated', [
            'provider' => MpesaStkCallback::PROVIDER_NCBA,
            'account' => $this->till,
            'amount' => $amount,
            'accepted' => isset($response['CheckoutRequestID']),
        ]);

        $record = new MpesaStkCallback;
        $record->forceFill($owner);
        $record->provider = MpesaStkCallback::PROVIDER_NCBA;
        $record->phone = $phone;
        // Never handed to anyone (NCBA calls nobody back); kept so the row looks
        // like every other push and the nonce column stays unique per push.
        $record->callback_nonce = bin2hex(random_bytes(32));
        $record->checkout_request_id = $response['CheckoutRequestID'] ?? null;
        $record->callback = json_encode($response);
        $record->save();

        if ($record->checkout_request_id !== null) {
            PollNcbaStkPush::dispatch($record->id)->delay(now()->addSeconds(PollNcbaStkPush::FIRST_CHECK_SECONDS));
        }

        return $this->pushOutcome($response, $extra);
    }

    /**
     * Raise the prompt through Co-operative Bank's STK API, record it, and
     * answer the app in Daraja's shape.
     *
     * Unlike NCBA, the reference is OURS (the bank echoes it), so the record is
     * written BEFORE the bank is called: a callback that beats our own response
     * finds it, and a request that times out can still be asked about -- "no
     * answer" is not "no prompt". That reference stands where Daraja's
     * CheckoutRequestID does, so the app needs no change to pay a Co-op bus.
     * The outcome is settled by PollCoopStkPush through applyStkResult.
     *
     * @param  array{booking_id?: int, qrcode_payment_id?: int}  $owner
     */
    private function pushThroughCoop(array $owner, string $phone, int $amount, array $extra = []): JsonResponse
    {
        $vehicle = $this->bankVehicle;
        $coop = app(CoopStkClient::class);
        // No token, nothing sent: say so now rather than hold the booking for a prompt that cannot come.
        if ($coop->token() === null) {
            return $this->darajaUnavailable();
        }
        $reference = CoopStkClient::newReference();

        $record = new MpesaStkCallback;
        $record->forceFill($owner);
        $record->provider = MpesaStkCallback::PROVIDER_COOP;
        $record->phone = $phone;
        $record->callback_nonce = $reference;
        // "No answer yet", in the form openPush already reads as unconfirmed.
        $record->callback = json_encode(null);
        $record->save();

        // The bus's operator code is what tells the bank whose account the
        // money goes to. The narration is the bus's TILL: the bank's payment
        // notification for this money comes back as "receipt~<narration>~phone~
        // COOP<reference>", and its second field is what the feed matches a bus
        // by -- exactly as a passenger paying the till by hand. Anything else
        // there ("Fare KDY688D", 2026-11-26) recorded the fare against no bus.
        $till = (string) $vehicle?->merchant_short_code;
        $narration = $till !== '' ? $till : preg_replace('/\s+/', '', (string) $vehicle?->plate);
        $answer = $coop->initiate($reference, $phone, $amount, $narration, (string) $vehicle?->coop_operator_code);

        // The bank re-files buses under new codes on its own clock. Until it has,
        // the new code is refused with no prompt sent, so one retry under the
        // previous code is safe -- under a fresh reference, recorded first.
        $fallback = (string) $vehicle?->coop_operator_code_fallback;
        if ($answer?->unknownOperator() && $fallback !== '' && $fallback !== (string) $vehicle?->coop_operator_code) {
            Log::warning('coop stk: operator code not set up at the bank, retried with the previous one', [
                'plate' => $vehicle?->plate, 'code' => $vehicle?->coop_operator_code, 'fallback' => $fallback,
            ]);
            $reference = CoopStkClient::newReference();
            $record->callback_nonce = $reference;
            $record->save();
            $answer = $coop->initiate($reference, $phone, $amount, $narration, $fallback);
        }

        // Daraja's field names, so pushOutcome, openPush and the app read it
        // unchanged. Three answers, not two: accepted; plainly refused (no
        // prompt went out); and anything else -- nothing readable, or a 2xx
        // with a code we do not know -- which is "unconfirmed": the prompt may
        // be on the handset, so the booking is held and the bank is asked.
        $response = null;
        if ($answer !== null && ($answer->accepted() || $answer->refused())) {
            // {"PayResponse": null} carries no words: the bank has not set this
            // bus up for prompts.
            $description = (string) ($answer->description()
                ?? ($answer->accepted() ? '' : 'The bank could not send a payment prompt for this vehicle.'));
            $response = array_filter([
                'MerchantRequestID' => $reference,
                'CheckoutRequestID' => $answer->accepted() ? $reference : null,
                'ResponseCode' => $answer->accepted() ? '0' : (in_array($answer->code(), [null, '0', '00'], true) ? '1' : (string) $answer->code()),
                'ResponseDescription' => $description,
                'CustomerMessage' => $description,
                'CoopMessageCode' => $answer->code(),
                'CoopRefused' => $answer->accepted() ? null : true,
                'provider' => MpesaStkCallback::PROVIDER_COOP,
            ], fn ($v) => $v !== null);
        } elseif ($answer !== null) {
            Log::warning('coop stk: push answer neither accepted nor refused - treated as unconfirmed', [
                'status' => $answer->status, 'code' => $answer->code(), 'description' => $answer->description(),
            ]);
        }

        Log::info('stk push initiated', [
            'provider' => MpesaStkCallback::PROVIDER_COOP,
            'account' => $vehicle?->merchant_short_code,
            'amount' => $amount,
            'accepted' => isset($response['CheckoutRequestID']),
        ]);

        $record->checkout_request_id = $response['CheckoutRequestID'] ?? null;
        $record->callback = json_encode($response);
        $record->save();

        // Asked about unless the bank plainly refused it: an unanswered request
        // may still have put a prompt on the handset.
        if (! CoopStkSettlement::wasRefused($record)) {
            PollCoopStkPush::dispatch($record->id)->delay(now()->addSeconds(PollCoopStkPush::FIRST_CHECK_SECONDS));
        }

        return $this->pushOutcome($response, $extra);
    }

    /** Safaricom did not hand us a token: their problem or our credentials, either way not the passenger's session. */
    private function darajaUnavailable(): JsonResponse
    {
        return response()->json(['error' => 'M-Pesa is not responding. Try again in a moment.'], 503);
    }

    /**
     * POST an STK request to Daraja and return its decoded answer, as the two
     * push methods always have -- but over the Http client rather than raw curl,
     * so a test can fake Safaricom and the happy path is finally exercised.
     *
     * A non-2xx or a non-JSON body is logged at WARNING. It was Log::info, and
     * production runs at `warning`, so the one line that would have said why a
     * push never reached a handset was dropped on the floor.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function pushToDaraja(array $payload, string $token): ?array
    {
        try {
            $res = Http::withToken($token)
                ->timeout(20)
                ->acceptJson()
                ->post($this->url.'.safaricom.co.ke/mpesa/stkpush/v1/processrequest', $payload);
        } catch (Throwable $e) {
            Log::warning('stk push: daraja unreachable', ['reference' => $payload['AccountReference'] ?? null, 'error' => $e->getMessage()]);

            return null;
        }

        $response = $res->json();

        if (! $res->successful() || ! is_array($response)) {
            // Daraja's error body names the problem ("Invalid Access Token",
            // "Bad Request - Invalid PhoneNumber") and carries no secret.
            Log::warning('stk push: daraja refused', [
                'status' => $res->status(),
                'reference' => $payload['AccountReference'] ?? null,
                'body' => mb_substr((string) $res->body(), 0, 500),
            ]);
        }

        return is_array($response) ? $response : null;
    }

    public function generateAccessToken()
    {
        try {
            $res = Http::withBasicAuth((string) $this->consumer_key, (string) $this->consumer_secret)
                ->timeout(15)
                ->acceptJson()
                ->get($this->url.'.safaricom.co.ke/oauth/v1/generate', ['grant_type' => 'client_credentials']);
        } catch (Throwable $e) {
            Log::warning('daraja token request failed', ['shortcode' => $this->BusinessShortCode, 'error' => $e->getMessage()]);

            return '';
        }

        if (! $res->ok() || ! is_string($res->json('access_token'))) {
            // Was Log::info, which production drops. The status is the whole
            // diagnosis -- 400 is Daraja for "these are not my credentials".
            Log::warning('daraja token request failed', [
                'shortcode' => $this->BusinessShortCode,
                'status' => $res->status(),
                'body' => mb_substr((string) $res->body(), 0, 300),
            ]);

            return '';
        }

        return $res->json('access_token');
    }

    /**
     * J-son Response to M-pesa API feedback - Success or Failure
     */
    public function createValidationResponse($result_code, $result_description)
    {
        $result = json_encode(['ResultCode' => $result_code, 'ResultDesc' => $result_description]);
        $response = new Response;
        $response->headers->set('Content-Type', 'application/json; charset=utf-8');
        $response->setContent($result);

        return $response;
    }

    /**
     *  M-pesa Validation Method
     * Safaricom will only call your validation if you have requested by writing an official letter to them
     */
    public function mpesaValidation(Request $request)
    {
        $result_code = '0';
        $result_description = 'Accepted validation request.';

        return $this->createValidationResponse($result_code, $result_description);
    }

    /**
     * Legacy callback path: `stk/push/response?booking_id=<id>`.
     *
     * This used to mark bookings paid from a guessable, client-supplied id on
     * an unauthenticated route. It now records the attempt and does nothing
     * else. Any hit here after in-flight pushes have drained is an attack.
     */
    public function stkResponseLegacy(Request $request)
    {
        Log::warning('Legacy STK callback path hit - no payment applied', [
            'ip' => $request->ip(),
            'booking_id' => $request->input('booking_id'),
            'qrcode_payment_id' => $request->input('qrcode_payment_id'),
        ]);

        return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Endpoint retired'], 410);
    }

    /**
     * Daraja STK callback, keyed by an unguessable per-payment nonce.
     *
     * The booking / QR payment is resolved from the STORED push record, never
     * from request input, so a forged callback cannot target an arbitrary
     * booking. `processed_at` makes Daraja's retries idempotent.
     */
    public function stkResponse(Request $request, string $brand, string $nonce)
    {
        // $brand is the leading `{brand}` route segment; the brand DB is already
        // active (ResolveBrandFromRoute ran). It is accepted here only so the
        // nonce binds to the correct method argument.
        $stkRecord = MpesaStkCallback::where('callback_nonce', $nonce)->first();

        if ($stkRecord === null) {
            Log::warning('STK callback with unknown nonce', [
                'ip' => $request->ip(),
            ]);

            // Deliberately opaque: don't confirm whether a nonce exists.
            return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Rejected'], 404);
        }

        if ($stkRecord->isProcessed()) {
            // Replay - already applied. Ack so Daraja stops retrying.
            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Already processed']);
        }

        $content = json_decode($request->getContent());

        $paid = null;
        if ($content->Body->stkCallback->ResultCode == 0) {
            $items = $content->Body->stkCallback->CallbackMetadata->Item;
            $paid = ['amount' => 0.0, 'transid' => '', 'transdate' => '', 'phone' => ''];
            foreach ($items as $item) {
                $name = (string) $item->Name;
                if ($name != 'Balance') {
                    $paid['amount'] = $name == 'Amount' ? (float) $item->Value : $paid['amount'];
                    $paid['transid'] = $name == 'MpesaReceiptNumber' ? (string) $item->Value : $paid['transid'];
                    $paid['transdate'] = $name == 'TransactionDate' ? ''.substr((string) $item->Value, 0, 4).'-'.substr((string) $item->Value, 4, 2).'-'.substr((string) $item->Value, 6, 2).' '.substr((string) $item->Value, 8, 2).':'.substr((string) $item->Value, 10, 2).':'.substr((string) $item->Value, 12, 2) : $paid['transdate'];
                    $paid['phone'] = $name == 'PhoneNumber' ? (string) $item->Value : $paid['phone'];
                }
            }
        }

        return $this->applyStkResult(
            $stkRecord,
            $brand,
            isset($content->Body->stkCallback->ResultCode) ? (int) $content->Body->stkCallback->ResultCode : null,
            isset($content->Body->stkCallback->ResultDesc) ? (string) $content->Body->stkCallback->ResultDesc : null,
            $paid,
            $content,
        );
    }

    /**
     * Apply a push's final answer to its booking or QR payment.
     *
     * The ONE settlement for an STK push, whichever rail raised it: Safaricom's
     * callback above, or NCBA's query (NcbaStkSettlement), which has no callback
     * and so arrives here from a poller. Both must leave exactly the same trail:
     * booking paid and crew told, a second fare flagged for refund, a fare on a
     * finished trip settled, a QR payer credited.
     *
     * @param  array{amount: float, transid: string, transdate: string, phone: string}|null  $paid
     *                                                                                              null when the push did not take money
     * @param  mixed  $raw  the provider's answer, kept on the receipt row
     */
    public function applyStkResult(MpesaStkCallback $stkRecord, ?string $brand, ?int $resultCode, ?string $resultDesc, ?array $paid, mixed $raw): ?JsonResponse
    {
        // What the provider said, kept on the push record -- success included.
        // A failed push used to leave nothing but processed_at, so the status
        // poll could only say "failed" and the passenger was never told the
        // difference between "you cancelled", "no PIN in time" and
        // "insufficient funds". StkStatusController turns the code into words.
        $stkRecord->result_code = $resultCode;
        $stkRecord->result_desc = $resultDesc === null ? null : mb_substr($resultDesc, 0, 255);

        if ($paid !== null) {
            $amount = (float) $paid['amount'];
            $transid = (string) $paid['transid'];
            $transdate = (string) $paid['transdate'];
            $phone = (string) $paid['phone'];
            $content = $raw;
            // Identity comes from the stored push record, NOT from the request.
            $bookingId = $stkRecord->booking_id;
            $qrcodePaymentId = $stkRecord->qrcode_payment_id;

            if ($bookingId > 0) {
                $bookings = Booking::find($bookingId);

                if ($bookings === null) {
                    Log::error('STK callback for missing booking', ['booking_id' => $bookingId]);

                    // Money received that can't be matched to a booking → super console.
                    app(PaymentReconciliationAlerter::class)
                        ->record($brand, (string) $bookingId, (float) $amount);

                    return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Unknown booking'], 404);
                }

                // PAID TWICE. The booking was already settled -- by an earlier
                // prompt, or with points -- and this money is a second fare for
                // one ride. It is real and on the till, so the receipt is kept
                // like any other; but the ride is not sold again and the crew
                // is not told twice. It goes to the super console as money
                // that needs giving back, with the receipt to find it by.
                if ((bool) $bookings->paid) {
                    Log::error('STK callback: booking already paid - second payment received', [
                        'booking_id' => $bookingId, 'receipt' => $transid, 'amount' => $amount,
                        'paid_with' => $bookings->payment_method?->value ?? $bookings->payment_method,
                    ]);

                    $duplicate = new MpesaBookingCallback;
                    $duplicate->transid = $transid;
                    $duplicate->phone = $phone;
                    $duplicate->transdate = Carbon::parse($transdate);
                    $duplicate->booking_id = $bookingId;
                    $duplicate->amount = $amount;
                    $duplicate->callback = json_encode($content);
                    $duplicate->save();

                    app(PaymentReconciliationAlerter::class)
                        ->record($brand, 'overpaid booking '.$bookingId.' '.$transid, (float) $amount);

                    $stkRecord->processed_at = now();
                    $stkRecord->save();

                    return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
                }

                $bookings->paid = true;
                // The rail that SETTLED it, not the one the app intended at
                // reservation. payment_method was stamped from the reserve
                // request and never touched again, so a booking reserved with
                // "loyalty_points" in mind and then paid by STK read as a points
                // ride on every list -- and a points ride collects no revenue.
                $bookings->payment_method = PaymentMethod::Mpesa;
                $bookings->save();

                $mpesaBookingCallback = new MpesaBookingCallback;
                $mpesaBookingCallback->transid = $transid;
                $mpesaBookingCallback->phone = $phone;
                $mpesaBookingCallback->transdate = Carbon::parse($transdate);
                $mpesaBookingCallback->booking_id = $bookingId;
                $mpesaBookingCallback->amount = $amount;
                $mpesaBookingCallback->callback = json_encode($content);
                $mpesaBookingCallback->save();

                // The money is real either way -- it is on the till -- but the
                // ride may not be: the passenger opened the PIN prompt while the
                // trip was live and the crew ended it before Safaricom answered.
                // A paid booking on a dead trip has nobody left to no-show it,
                // so it is settled here, the moment the money lands -- and the
                // crew is not told about a fare on a trip they have finished.
                if (! $this->settledBecauseTripIsOver($bookings)) {
                    $this->paymentsNotification($bookingId);
                }
            } else {
                // ONE SETTLEMENT PER FARE, under a lock on the fare row. Two
                // settlers can hold the same push: Safaricom's callback, and
                // payments:reconcile, whose STK Push Query answered "paid"
                // while that callback was on its way. Each read the fare
                // unpaid before the other wrote. Without the lock both flipped
                // it, both wrote a receipt -- the second one the checkout id
                // standing in for a code -- and both awarded the rewards, so
                // the fare counted twice in every revenue sum.
                $receipt = new MpesaQrcodePayment;
                $receipt->transid = $transid;
                $receipt->phone = $phone;
                $receipt->transdate = Carbon::parse($transdate);
                $receipt->qrcode_payment_id = $qrcodePaymentId;
                $receipt->amount = $amount;
                $receipt->callback = json_encode($content);

                $outcome = DB::transaction(function () use ($qrcodePaymentId, $receipt, $stkRecord): array {
                    // Locked by the bare row: the model's tenant scopes add
                    // subqueries FOR UPDATE has no business with.
                    $locked = DB::table('qrcode_payments')->where('id', $qrcodePaymentId)->lockForUpdate()->first(['id', 'status']);
                    $qrcodePayment = $locked === null ? null : QrcodePayment::find($qrcodePaymentId);
                    if ($qrcodePayment === null) {
                        return ['missing', null];
                    }

                    if ((bool) $locked->status) {
                        // Already paid. The same payment told twice adds
                        // nothing: this push settled by the other settler while
                        // we waited on the lock, a stand-in for the code, or the
                        // code we already hold. A real code on a push nobody
                        // settled is a second fare: kept, like a booking's, and
                        // sent for giving back.
                        $settledElsewhere = DB::table('mpesa_stk_callbacks')->where('id', $stkRecord->id)->whereNotNull('processed_at')->exists();
                        $held = MpesaQrcodePayment::where('qrcode_payment_id', $qrcodePaymentId)->pluck('transid')->all();
                        if ($settledElsewhere
                            || StandInReceipt::is($receipt->transid, $stkRecord->checkout_request_id)
                            || in_array($receipt->transid, $held, true)) {
                            return ['repeat', $qrcodePayment];
                        }
                        $receipt->save();

                        return ['overpaid', $qrcodePayment];
                    }

                    $qrcodePayment->status = true;
                    $qrcodePayment->save();
                    $receipt->save();

                    return ['paid', $qrcodePayment];
                });

                [$result, $qrcodePayment] = $outcome;

                if ($result === 'missing') {
                    Log::error('STK callback for missing qrcode payment', ['qrcode_payment_id' => $qrcodePaymentId]);

                    // Money received that can't be matched to a QR payment → super console.
                    app(PaymentReconciliationAlerter::class)
                        ->record($brand, (string) $qrcodePaymentId, (float) $amount);

                    return response()->json(['ResultCode' => 1, 'ResultDesc' => 'Unknown payment'], 404);
                }

                if ($result === 'overpaid') {
                    Log::error('STK callback: QR fare already paid - second payment received', [
                        'qrcode_payment_id' => $qrcodePaymentId, 'receipt' => $transid, 'amount' => $amount,
                    ]);
                    app(PaymentReconciliationAlerter::class)
                        ->record($brand, 'overpaid qr fare '.$qrcodePaymentId.' '.$transid, (float) $amount);
                }

                if ($result === 'paid') {
                    $this->awardQrRewards($qrcodePayment, $phone, (float) $amount);
                }
                // $this->paymentsNotification($qrcodePaymentId);
            }
        }

        // Mark applied whatever the ResultCode, so a failed attempt's nonce
        // cannot be reused to submit a forged success later.
        $stkRecord->processed_at = now();
        $stkRecord->save();

        return null;
    }

    /**
     * Credit BOTH reward schemes for a QR-code fare.
     *
     * A QR scan is an in-app payment, which is the whole basis on which rewards
     * are earned: a direct till payment needs no app and proves no app use, so it
     * earns nothing (see C2bPaymentRecorder). The two rails that do earn are an
     * STK push against a booking — handled by the BookingPaid listeners — and
     * this one.
     *
     * Both schemes were blind to it, for the same structural reason: each keyed
     * earning on a Booking, and a QR fare writes a QrcodePayment instead. For
     * loyalty that was a regression, since the legacy earner did credit QR
     * payments (GenerateUserPoints looped MpesaQrcodePayment rows).
     *
     * SACCO points and carbon credits are separate schemes and both are due:
     * loyalty is the SACCO's own, spendable on its buses; carbon credits are the
     * platform's, earned across every SACCO and brand. One fare, two ledgers.
     *
     * The payer is usually already known: QrcodePayment carries user_id, because
     * a passenger scans while signed in. The callback's phone number is the
     * fallback for rows where it is null.
     *
     * Loaded WITHOUT GLOBAL SCOPES — this runs in an unauthenticated webhook, and
     * a scoped lookup would resolve against no user and hand back nothing,
     * silently costing the credit.
     *
     * The two credits are guarded SEPARATELY on purpose: they are independent
     * ledgers, and a failure in one must not cost the passenger the other.
     * Neither may turn a completed payment into an error Safaricom will retry.
     */
    private function awardQrRewards(QrcodePayment $qrcodePayment, ?string $phone, float $amount): void
    {
        $loyalty = app(LoyaltyService::class);

        $vehicle = Vehicle::withoutGlobalScopes()->find($qrcodePayment->vehicle_id);

        $userId = $qrcodePayment->user_id !== null
            ? (int) $qrcodePayment->user_id
            : $loyalty->passengerIdForPhone($phone);

        if ($userId === null) {
            return; // nobody to credit
        }

        // The SACCO's own points, spendable on its buses.
        try {
            if ($vehicle !== null && $vehicle->sacco_id !== null) {
                $loyalty->earnForFare(
                    userId: $userId,
                    saccoId: (int) $vehicle->sacco_id,
                    amount: $amount,
                    sourceType: 'qrcode_payment',
                    sourceId: (int) $qrcodePayment->id,
                );
            }
        } catch (Throwable $e) {
            Log::error('loyalty earn failed for qr payment', [
                'qrcode_payment_id' => $qrcodePayment->id,
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);
        }

        // The platform's carbon credits — no SACCO needed, the passenger holds
        // one balance across every SACCO and brand.
        try {
            app(CarbonCreditService::class)->earnForFare(
                userId: $userId,
                amount: $amount,
                sourceType: 'qrcode_payment',
                sourceId: (int) $qrcodePayment->id,
            );
        } catch (Throwable $e) {
            Log::error('carbon credit earn failed for qr payment', [
                'qrcode_payment_id' => $qrcodePayment->id,
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * M-pesa Transaction confirmation method, we save the transaction in our databases
     */
    public function mpesaConfirmation(Request $request)
    {
        Log::info($request->getContent());
        $content = json_decode($request->getContent());

        $transid = $content->TransID;
        $msisdn = $content->MSISDN;
        $transamount = $content->TransAmount;
        $transtime = Carbon::parse($content->TransTime);
        $firstname = isset($content->FirstName) ? $content->FirstName : '';
        $middlename = isset($content->MiddleName) ? $content->MiddleName : '';
        $lastname = isset($content->LastName) ? $content->LastName : '';
        $thirdpartytransid = isset($content->ThirdPartyTransID) ? $content->ThirdPartyTransID : '';
        $orgaccountbalance = isset($content->OrgAccountBalance) ? $content->OrgAccountBalance : '';
        $invoicenumber = isset($content->InvoiceNumber) ? $content->InvoiceNumber : '';
        // should come with the id of the queue
        $billreference = isset($content->BillRefNumber) ? $content->BillRefNumber : '';
        $business_short_code = isset($content->BusinessShortCode) ? $content->BusinessShortCode : '';
        $transtype = isset($content->TransactionType) ? $content->TransactionType : '';

        // save to db
        if (\DB::table('mpesas')->where('TransID', $transid)->count() == 0) {
            $id = \DB::table('mpesas')->insertGetId([
                'user_id' => 0,
                'TransID' => $transid,
                'MSISDN' => $msisdn,
                'TransAmount' => $transamount,
                'TransTime' => $transtime,
                'FirstName' => $firstname,
                'LastName' => $lastname,
                'MiddleName' => $middlename,
                'BusinessShortCode' => $business_short_code,
                'isUsed' => 0,
                'TransactionType' => $transtype,
                'ThirdPartyTransID' => $thirdpartytransid,
                'InvoiceNumber' => $invoicenumber,
                'BillRefNumber' => $billreference,
                'created_at' => \Carbon\Carbon::now(),
            ]);
            if ($id > 0) {
                $car = \DB::table('buses')->where('merchant_short_code', $billreference)->first();
                $car_id = $car != null ? $car->id : 0;
                \DB::table('transactions')->insert(['status' => 1, 'amount' => $transamount, 'mpesa_id' => $id, 'cash_id' => 0, 'bank_id' => 0, 'approve_by' => 0, 'car_id' => $car_id, 'created_at' => $transtime]);
                \DB::table('passengers')->where('id', $billreference)->update(['status' => 1]);
            }
        }

        $response = new Response;
        $response->headers->set('Content-Type', 'text/xml; charset=utf-8');
        $response->setContent(json_encode(['C2BPaymentConfirmationResult' => 'Success']));

        return $response;
    }

    // REMOVED: mpesaRegisterUrls().
    //
    // It called Daraja's c2b/v1/registerurl with three hard-coded values:
    //
    //   ShortCode       '174379'  <- Safaricom's public SANDBOX shortcode
    //   ConfirmationURL https://komiut.co.ke/api/transaction/confirmation
    //   ValidationURL   https://komiut.co.ke/api/validation
    //
    // Both URLs point at the OLD system (komiut.co.ke, a live host in
    // ap-northeast-3), not at this one. The method was never routed, so it
    // never ran — but calling it from tinker would have re-pointed C2B
    // callbacks for that shortcode away from this deployment, and it ignored
    // the per-SACCO shortcodes this system actually uses.
    //
    // Registering callback URLs re-routes real money and must not be a
    // hard-coded method with no arguments. When this system needs to own its
    // own C2B registration, add it deliberately: shortcode supplied by the
    // caller, URLs derived from this deployment's own config, and the whole
    // thing behind an explicit confirmation.

    public function paymentsNotification($booking_id)
    {
        $title = 'Payments Received';
        // $message = '';
        $user = Booking::with('to', 'from', 'queue.route.from', 'queue.route.to', 'user.firebase_tokens')->where('id', $booking_id)->first();
        if ($user->user->firebase_tokens->count() > 0) {
            $from = $user->queue->route->from->name;
            $to = $user->queue->route->to->name;
            if ($user->from != null) {
                $from = $user->from->name;
            }
            if ($user->to != null) {
                $to = $user->to->name;
            }

            $message = 'KSH '.number_format($user->amount, 2).' received for '.$from.' to '.$to;
            $tokens = $user->user->firebase_tokens->pluck('firebase_token');
            // $SERVER_API_KEY = 'AAAA72hVmKE:APA91bH7XEOwYftT006HjbaJFQB__VxB6Wc9funpAge8DRBxAbdSxta-ALRaup2_rXfkduwkGxO5VVnSa2h-zu86fh7R1PbT-NsbN3FoL2wAjE8W6TTiI6SYuQbk8zD1n55bN0tCKDPe';

            foreach ($tokens as $token) {
                dispatch(new SendFCMJob($token, $title, $message, 'payments', $booking_id));
            }
            /*$data = [
                "registration_ids" => $tokens,
                //"to" => "$token",
                "notification" => [
                    "title" => "$title",
                    "body" => "$message",
                    "sound" => "default",
                    //"badge" => "1",
                ],
                "data" => [
                    "booking_id" => $booking_id,
                    "queue_type" => $user->tripId == 0 ? 0 : 1
                ],
                "priority" => 10
            ];
            $dataString = json_encode($data);

            $headers = [
                'Authorization: key=' . $SERVER_API_KEY,
                'Content-Type: application/json',
            ];

            $ch = curl_init();

            curl_setopt($ch, CURLOPT_URL, 'https://fcm.googleapis.com/fcm/send');
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $dataString);

            $response = curl_exec($ch);
            return $response;
            //dd($response);*/
        } else {
            return 'User not found';
        }
    }

    public function qrcodePaymentsNotification($qrcode_payment_id)
    {
        $title = 'Payments Received';
        // $message = '';
        $user = QrcodePayment::with('vehicle.sacco', 'user.firebase_tokens')->where('id', $qrcode_payment_id)->first();
        if ($user->user != null) {
            if ($user->user->firebase_tokens->count() > 0) {

                $message = 'KSH '.number_format($user->amount, 2).' received for as payments for '.$user->vehicle->plate;
                $tokens = $user->user->firebase_tokens->pluck('firebase_token');
                foreach ($tokens as $token) {
                    dispatch(new SendFCMJob($token, $title, $message, 'qrcode_payments', $qrcode_payment_id));
                }

            }
        }
    }
}
