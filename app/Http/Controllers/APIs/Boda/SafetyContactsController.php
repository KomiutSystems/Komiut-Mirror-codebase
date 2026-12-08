<?php

declare(strict_types=1);

namespace App\Http\Controllers\APIs\Boda;

use App\Http\Controllers\Controller;
use App\Models\Boda\BodaSafetyContact;
use App\Services\Boda\DispatchResult;
use App\Services\Boda\Safety\SafetyContacts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * @group Boda — safety
 *
 * Emergency contacts: one list per user, served under boda/passenger/contacts
 * and boda/rider/contacts (the rider routes need a rider profile). At most 3,
 * Kenyan mobiles stored as +254.... Trip shares and SOS text these.
 */
class SafetyContactsController extends Controller
{
    public function __construct(private readonly SafetyContacts $contacts) {}

    /**
     * My emergency contacts
     *
     * @authenticated
     *
     * @response 200 {"contacts": [{"id": 1, "name": "Mama", "phone": "+254712345678"}], "max": 3}
     */
    public function index(Request $request): JsonResponse
    {
        if (($refused = $this->riderGate($request)) !== null) {
            return $refused;
        }

        return response()->json([
            'contacts' => $this->contacts->list((int) auth()->id())->map(fn (BodaSafetyContact $c): array => $c->view())->values(),
            'max' => SafetyContacts::max(),
        ]);
    }

    /**
     * Add an emergency contact
     *
     * @authenticated
     *
     * @bodyParam name string required Up to 60 characters. Example: Mama
     * @bodyParam phone string required A Kenyan mobile. Example: 0712345678
     *
     * @response 201 {"contact": {"id": 1, "name": "Mama", "phone": "+254712345678"}}
     * @response 409 {"error": "You can have up to 3 emergency contacts.", "reason": "contacts_full", "max": 3}
     * @response 409 {"error": "That number is already one of your contacts.", "reason": "contact_exists", "contact_id": 1}
     */
    public function store(Request $request): JsonResponse
    {
        if (($refused = $this->riderGate($request)) !== null) {
            return $refused;
        }
        $v = Validator::make($request->all(), ['name' => 'required|string|max:60', 'phone' => 'required|string|max:20']);
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }
        $phone = SafetyContacts::phone((string) $request->input('phone'));
        if ($phone === null) {
            return $this->badPhone();
        }

        return $this->json($this->contacts->add($request->user(), trim((string) $request->input('name')), $phone));
    }

    /**
     * Change an emergency contact
     *
     * @authenticated
     *
     * @urlParam contact integer required Example: 1
     *
     * @bodyParam name string Up to 60 characters. Example: Mum
     * @bodyParam phone string A Kenyan mobile. Example: 0712345678
     *
     * @response 200 {"contact": {"id": 1, "name": "Mum", "phone": "+254712345678"}}
     * @response 404 {"error": "That contact was not found.", "reason": "not_found"}
     */
    public function update(Request $request): JsonResponse
    {
        if (($refused = $this->riderGate($request)) !== null) {
            return $refused;
        }
        $v = Validator::make($request->all(), ['name' => 'sometimes|required|string|max:60', 'phone' => 'sometimes|required|string|max:20']);
        $v->after(function ($v) use ($request): void {
            if (! $request->has('name') && ! $request->has('phone')) {
                $v->errors()->add('name', 'Send a name or a phone.');
            }
        });
        if ($v->fails()) {
            return response()->json(['errors' => $v->messages()], 400);
        }
        $phone = null;
        if ($request->has('phone')) {
            $phone = SafetyContacts::phone((string) $request->input('phone'));
            if ($phone === null) {
                return $this->badPhone();
            }
        }
        $name = $request->has('name') ? trim((string) $request->input('name')) : null;

        return $this->json($this->contacts->update($request->user(), (int) $request->route('contact'), $name, $phone));
    }

    /**
     * Remove an emergency contact
     *
     * @authenticated
     *
     * @urlParam contact integer required Example: 1
     *
     * @response 200 {"deleted": true}
     * @response 404 {"error": "That contact was not found.", "reason": "not_found"}
     */
    public function destroy(Request $request): JsonResponse
    {
        if (($refused = $this->riderGate($request)) !== null) {
            return $refused;
        }

        return $this->json($this->contacts->delete($request->user(), (int) $request->route('contact')));
    }

    /** The rider routes need a rider profile (any status). */
    private function riderGate(Request $request): ?JsonResponse
    {
        if ($request->route('side') !== 'rider') {
            return null;
        }
        [, $refused] = RiderController::resolveRider();

        return $refused;
    }

    private function badPhone(): JsonResponse
    {
        return response()->json(['errors' => ['phone' => [SafetyContacts::BAD_PHONE]]], 400);
    }

    private function json(DispatchResult $r): JsonResponse
    {
        return response()->json($r->body, $r->status);
    }
}
