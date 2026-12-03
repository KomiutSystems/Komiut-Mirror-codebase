<?php

declare(strict_types=1);

namespace App\Models\Scopes;

use App\Support\PlatformConsole;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;

/**
 * Constrains brand-owned models to the brand of the current request.
 *
 * Unlike SaccoScope (keyed on the authenticated user), the brand is a property
 * of the request/app — set by ResolveBrand into Context — so passengers, drivers
 * and admins alike only ever see the operational data of the app they opened.
 *
 * THE EXCEPTIONS ARE OWNERSHIP BOUNDARIES, which brand must not cut across —
 * see boundedBySomethingTighter(). A super admin sits above every boundary; a
 * SACCO admin is already confined by SaccoScope to their own SACCO, which spans
 * brands when the SACCO does; and a bank is confined by FinancierScope to the
 * buses it financed, which is exactly the view the banks asked for. Passengers
 * are exempt too (ridesAcrossBrands). Crew always carry a SACCO, so in practice
 * only unauthenticated callers -- callbacks, driver login, public pages -- stay
 * brand-scoped.
 *
 * When no brand is active (console commands, non-brand requests, queued jobs with
 * no brand), it does not scope — matching how those contexts already behave.
 */
final class BrandScope implements Scope
{
    /**
     * Is this caller already confined by an OWNERSHIP boundary, which brand must
     * not then cut across?
     *
     * Brand is a property of the app somebody opened. It is the right wall for a
     * passenger or a driver, who should only ever see the operational data of
     * the product in front of them. It is the wrong wall for anyone whose access
     * is defined by whose money it is:
     *
     *   - A SACCO admin administers a SACCO. NICCO runs 180 buses under two
     *     brands — 126 Komiut, 54 2Safiri — because 2Safiri carries the buses
     *     Co-op Bank financed. Brand-scoping their own finance officer showed
     *     him 126 of 180 and KES 892,585 of KES 1,430,420 on 2026-08-31, with
     *     nothing on screen saying so. SaccoScope already confines him, and to a
     *     tighter set than brand does.
     *
     *   - A bank sees the buses it financed, wherever they run. Co-op financed
     *     the 2Safiri fleet, so a Co-op viewer reaching the platform on the
     *     Komiut host would have been shown none of it. FinancierScope is that
     *     boundary and it is the one the banks asked for; brand cutting across
     *     it defeats the feature it was built alongside.
     *
     *   - A super admin sits above every boundary, as before.
     *
     * Passengers are exempted separately (ridesAcrossBrands).
     */
    private function boundedBySomethingTighter(User $user): bool
    {
        return PlatformConsole::seesAllTenants($user)
            || $user->isBankUser()
            || $user->currentSaccoId() !== null;
    }

    /**
     * A passenger is not split by brand at all (decided 2026-12-03).
     *
     * Brands exist because of the banks, not because of riders: a bus live on
     * a route is offered to whoever is going that way, from either app. With
     * the brand on, a Komiut passenger never saw KDW 978G (a Co-op, so 2Safiri,
     * NICCO bus) live on Alsops - Ambassadeur, and a 2Safiri passenger who did
     * got no SACCO and no fare for it, because NICCO's own row is Komiut.
     *
     * What a passenger may read is bounded by what is theirs (user_id) and by
     * SaccoScope's cross-tenant rules, never by brand -- their one wallet
     * already spans both brands. Money still follows the BUS: payments run
     * under the bus's brand (BusBrand::adopt) and settle to its bank.
     */
    private function ridesAcrossBrands(User $user): bool
    {
        return $user->isPassenger();
    }

    public function apply(Builder $builder, Model $model): void
    {
        if (! Context::has('brand')) {
            return;
        }

        $user = Auth::user();
        if ($user instanceof User && ($this->boundedBySomethingTighter($user) || $this->ridesAcrossBrands($user))) {
            return;
        }

        $brand = (string) Context::get('brand');

        $via = method_exists($model, 'getBrandVia') ? $model->getBrandVia() : null;

        if ($via === null) {
            $builder->where($model->getTable().'.brand', $brand);

            return;
        }

        // Reach the branded ancestor (a vehicle / sacco carrying the column).
        $builder->whereHas($via, static function (Builder $query) use ($brand): void {
            $query->where('brand', $brand);
        });
    }
}
