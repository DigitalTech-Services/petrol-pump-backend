<?php

namespace App\Http\Controllers;

use App\Models\FuelRate;
use App\Models\Nozzle;
use App\Models\NotificationPreference;
use App\Models\Station;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingsController extends Controller
{
    use ApiResponse;

    // Same format rules as StationController — gst/pan/phone are optional, but
    // when provided must match the standard Indian format; `(...)?` lets an
    // empty string still pass.
    private const NAME_RULE  = ['string', 'max:255', "regex:/^[A-Za-z][A-Za-z .'-]{1,254}$/"];
    private const GST_RULE   = ['string', 'max:20', 'regex:/^([0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z])?$/'];
    private const PAN_RULE   = ['string', 'max:20', 'regex:/^([A-Z]{5}[0-9]{4}[A-Z])?$/'];
    private const PHONE_RULE = ['string', 'max:20', 'regex:/^([6-9][0-9]{9})?$/'];

    // Settings/fuel-rates/nozzles belong to a single station, shared by whoever runs it.
    // A manager always resolves their own assigned station. An owner (read-only, see
    // role:user,sub_user on the GET routes) must pick a specific station via
    // ?station_id= — there's no "all stations" aggregate for single-station config.
    private function station(Request $request): ?Station
    {
        $user = $request->user();

        if ($user->type === 'user') {
            $stationId = $request->query('station_id');
            if ($stationId === null || $stationId === '') {
                return null;
            }

            return Station::where('id', (int) $stationId)
                ->where('user_id', $user->id)
                ->first();
        }

        return $user->station;
    }

    private const NO_STATION_MESSAGE = 'You are not assigned to a station yet — contact your owner.';

    // ──────────────────────────────────────────────────────────────────
    // STATION DETAILS
    // ──────────────────────────────────────────────────────────────────

    public function getStation(Request $request): JsonResponse
    {
        try {
            $station = $this->station($request);

            if (!$station) {
                return $this->success('Station settings fetched.', ['station' => null]);
            }

            return $this->success('Station settings fetched.', [
                'station' => $station->only(['id', 'name', 'dealer_code', 'address', 'city', 'state', 'gst', 'pan', 'phone']),
            ]);
        } catch (\Exception $e) {
            return $this->exceptionError($e);
        }
    }

    public function updateStation(Request $request): JsonResponse
    {
        try {
            $station = $this->station($request);
            if (!$station) {
                return $this->error(self::NO_STATION_MESSAGE, 422);
            }

            $data = $request->validate([
                'name'        => ['sometimes', ...self::NAME_RULE],
                'dealer_code' => 'sometimes|string|max:255',
                'address'     => 'sometimes|string',
                'city'        => 'sometimes|string|max:100',
                'state'       => 'sometimes|string|max:100',
                'gst'         => ['sometimes', ...self::GST_RULE],
                'pan'         => ['sometimes', ...self::PAN_RULE],
                'phone'       => ['sometimes', ...self::PHONE_RULE],
            ]);

            $station->update($data);

            return $this->success('Station settings updated.', [
                'station' => $station->fresh()->only(['id', 'name', 'dealer_code', 'address', 'city', 'state', 'gst', 'pan', 'phone']),
            ]);
        } catch (\Exception $e) {
            return $this->exceptionError($e);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // FUEL RATES
    // ──────────────────────────────────────────────────────────────────

    // Display-only labels/colors for the three known fuel types — never a rate
    // value. Actual rate/actual_rate always come from a real saved FuelRate row,
    // or 0 ("not configured yet") — never a fabricated number, since fuel rates
    // change daily and a stale placeholder would be actively misleading.
    private const FUEL_META = [
        'ms'    => ['name' => 'MS Petrol',  'abbr' => 'MS',  'type' => 'Motor Spirit',      'color' => '#f59e0b'],
        'hsd'   => ['name' => 'HSD Diesel', 'abbr' => 'HSD', 'type' => 'High Speed Diesel', 'color' => '#10b981'],
        'speed' => ['name' => 'Power',      'abbr' => 'SP',  'type' => 'Premium Petrol',    'color' => '#3b82f6'],
    ];

    // Builds one row per known fuel type, using the rate in effect on $date
    // (defaults to today) if one has been saved, else zeroed-out placeholders.
    private function fuelRatesResponse(int $stationId, ?string $date = null): array
    {
        return collect(self::FUEL_META)->map(function ($meta, $key) use ($stationId, $date) {
            $current = FuelRate::effectiveFor($stationId, $key, $date);

            return [
                'fuel_key'       => $key,
                'name'           => $current->name           ?? $meta['name'],
                'abbr'           => $current->abbr           ?? $meta['abbr'],
                'type'           => $current->type            ?? $meta['type'],
                'color'          => $current->color           ?? $meta['color'],
                'rate'           => (float) ($current->rate        ?? 0),
                'actual_rate'    => (float) ($current->actual_rate ?? 0),
                'effective_date' => $current?->effective_date?->toDateString(),
            ];
        })->values()->all();
    }

    // GET /settings/fuel-rates?station_id=&date=YYYY-MM-DD — date defaults to
    // today; the New Sale Entry form passes the sale's own date so it always
    // prefills with whatever rate was actually in effect on THAT day.
    public function getFuelRates(Request $request): JsonResponse
    {
        try {
            $station = $this->station($request);
            if (!$station) {
                return $this->error(self::NO_STATION_MESSAGE, 422);
            }

            return $this->success('Fuel rates fetched.', [
                'fuel_rates' => $this->fuelRatesResponse($station->id, $request->query('date')),
            ]);
        } catch (\Exception $e) {
            return $this->exceptionError($e);
        }
    }

    public function updateFuelRates(Request $request): JsonResponse
    {
        try {
            $station = $this->station($request);
            if (!$station) {
                return $this->error(self::NO_STATION_MESSAGE, 422);
            }

            $data = $request->validate([
                'rates'                  => 'required|array|min:1',
                'rates.*.fuel_key'       => 'required|string|max:20',
                'rates.*.name'           => 'sometimes|string|max:100',
                'rates.*.abbr'           => 'sometimes|string|max:10',
                'rates.*.type'           => 'sometimes|string|max:100',
                'rates.*.rate'           => 'required|numeric|min:0',
                'rates.*.actual_rate'    => 'sometimes|numeric|min:0',
                'rates.*.effective_date' => 'required|date',
                'rates.*.color'          => 'sometimes|string|max:20',
            ]);

            foreach ($data['rates'] as $r) {
                // Keyed by date too (not just station+fuel_key) — this appends a
                // new historical row instead of overwriting the previous rate, so
                // a past sale's margin can later use the rate that was actually
                // in effect that day. Saving twice for the same date still just
                // corrects that day's row.
                FuelRate::updateOrCreate(
                    ['station_id' => $station->id, 'fuel_key' => $r['fuel_key'], 'effective_date' => $r['effective_date']],
                    array_filter([
                        'name'        => $r['name']        ?? null,
                        'abbr'        => $r['abbr']         ?? null,
                        'type'        => $r['type']         ?? null,
                        'rate'        => $r['rate'],
                        'actual_rate' => $r['actual_rate']  ?? 0,
                        'color'       => $r['color']        ?? null,
                    ], fn($v) => $v !== null)
                );
            }

            return $this->success('Fuel rates updated.', [
                'fuel_rates' => $this->fuelRatesResponse($station->id),
            ]);
        } catch (\Exception $e) {
            return $this->exceptionError($e);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // TANK SIZES (total capacity in litres per fuel; null = not set)
    // ──────────────────────────────────────────────────────────────────

    private function tankSizesResponse(Station $station): array
    {
        $litres = fn($v) => $v === null ? null : (float) $v;

        return ['tank_sizes' => [
            'ms'    => $litres($station->tank_ms),
            'hsd'   => $litres($station->tank_hsd),
            'speed' => $litres($station->tank_speed),
        ]];
    }

    public function getTankSizes(Request $request): JsonResponse
    {
        try {
            $station = $this->station($request);
            if (!$station) {
                return $this->error(self::NO_STATION_MESSAGE, 422);
            }

            return $this->success('Tank sizes fetched.', $this->tankSizesResponse($station));
        } catch (\Exception $e) {
            return $this->error($e->getMessage(), 500);
        }
    }

    public function updateTankSizes(Request $request): JsonResponse
    {
        // Outside the try so a bad value is reported as a 422, not a 500
        $rule = 'present|nullable|numeric|min:1|max:9999999';
        $data = $request->validate(['ms' => $rule, 'hsd' => $rule, 'speed' => $rule]);

        try {
            $station = $this->station($request);
            if (!$station) {
                return $this->error(self::NO_STATION_MESSAGE, 422);
            }

            $station->update([
                'tank_ms'    => $data['ms'],
                'tank_hsd'   => $data['hsd'],
                'tank_speed' => $data['speed'],
            ]);

            return $this->success('Tank sizes updated.', $this->tankSizesResponse($station->fresh()));
        } catch (\Exception $e) {
            return $this->error($e->getMessage(), 500);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // NOZZLES
    // ──────────────────────────────────────────────────────────────────

    public function getNozzles(Request $request): JsonResponse
    {
        try {
            $station = $this->station($request);
            if (!$station) {
                return $this->error(self::NO_STATION_MESSAGE, 422);
            }
            $nozzles = Nozzle::where('station_id', $station->id)->get();

            return $this->success('Nozzles fetched.', ['nozzles' => $nozzles]);
        } catch (\Exception $e) {
            return $this->exceptionError($e);
        }
    }

    public function storeNozzle(Request $request): JsonResponse
    {
        try {
            $station = $this->station($request);
            if (!$station) {
                return $this->error(self::NO_STATION_MESSAGE, 422);
            }

            $data = $request->validate([
                'nozzle_id'    => 'required|string|max:20',
                'pump'         => 'required|string|max:50',
                'fuel'         => 'required|string|in:MS,HSD,Speed',
                'active'       => 'sometimes|boolean',
                'last_reading' => 'sometimes|string|max:30',
            ]);

            // Meter readings store nozzle IDs upper-cased — keep config consistent.
            $data['nozzle_id'] = strtoupper(trim($data['nozzle_id']));

            $nozzle = Nozzle::create(array_merge($data, ['station_id' => $station->id]));

            return $this->success('Nozzle added.', ['nozzle' => $nozzle], 201);
        } catch (\Exception $e) {
            return $this->exceptionError($e);
        }
    }

    public function updateNozzle(Request $request, int $id): JsonResponse
    {
        try {
            $station = $this->station($request);
            if (!$station) {
                return $this->error(self::NO_STATION_MESSAGE, 422);
            }
            $nozzle  = Nozzle::where('station_id', $station->id)->findOrFail($id);

            $data = $request->validate([
                'active'       => 'sometimes|boolean',
                'last_reading' => 'sometimes|string|max:30',
                'pump'         => 'sometimes|string|max:50',
                'fuel'         => 'sometimes|string|in:MS,HSD,Speed',
            ]);

            $nozzle->update($data);

            return $this->success('Nozzle updated.', ['nozzle' => $nozzle->fresh()]);
        } catch (\Exception $e) {
            return $this->exceptionError($e);
        }
    }

    public function destroyNozzle(Request $request, int $id): JsonResponse
    {
        try {
            $station = $this->station($request);
            if (!$station) {
                return $this->error(self::NO_STATION_MESSAGE, 422);
            }
            $nozzle  = Nozzle::where('station_id', $station->id)->findOrFail($id);
            $nozzle->delete();

            return $this->success('Nozzle removed.');
        } catch (\Exception $e) {
            return $this->exceptionError($e);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // NOTIFICATION PREFERENCES (personal — per manager login, not per station)
    // ──────────────────────────────────────────────────────────────────

    private array $defaultNotifications = [
        ['notif_key' => 'daily',   'icon' => '📊', 'label' => 'Daily Sales Summary',    'sub' => 'Email the owner a summary on each day\'s sales entry', 'enabled' => true],
        ['notif_key' => 'stock_variation', 'icon' => '⚠️', 'label' => 'Stock Variation Alert', 'sub' => 'Email the owner when stock variation exceeds 0.06% of sale', 'enabled' => true],
        ['notif_key' => 'stock',   'icon' => '🛢',  'label' => 'Low Stock Alert',         'sub' => 'Alert when fuel drops below threshold',     'enabled' => true],
        ['notif_key' => 'salary',  'icon' => '💰', 'label' => 'Monthly Salary Reminder', 'sub' => 'Remind on 28th to process payroll',         'enabled' => false],
        ['notif_key' => 'expense', 'icon' => '🧾', 'label' => 'High Expense Alert',      'sub' => 'Alert when daily expense exceeds ₹10,000',  'enabled' => true],
        ['notif_key' => 'meter',   'icon' => '📈', 'label' => 'Meter Variation Alert',   'sub' => 'Alert on large meter discrepancies',        'enabled' => false],
    ];

    public function getNotifications(Request $request): JsonResponse
    {
        try {
            $owner  = $request->user();
            $saved  = NotificationPreference::where('user_id', $owner->id)->get()->keyBy('notif_key');

            // Every default is listed (so newly added alerts show up for existing
            // users too), with the user's saved on/off applied on top.
            $notifs = collect($this->defaultNotifications)->map(fn($d) => array_merge($d, [
                'enabled' => $saved->has($d['notif_key']) ? (bool) $saved[$d['notif_key']]->enabled : $d['enabled'],
            ]))->values();

            return $this->success('Notification preferences fetched.', [
                'notifications' => $notifs,
            ]);
        } catch (\Exception $e) {
            return $this->exceptionError($e);
        }
    }

    public function updateNotifications(Request $request): JsonResponse
    {
        try {
            $owner = $request->user();

            $data = $request->validate([
                'notifications'              => 'required|array|min:1',
                'notifications.*.notif_key'  => 'required|string|max:30',
                'notifications.*.enabled'    => 'required|boolean',
            ]);

            foreach ($data['notifications'] as $n) {
                // Find the matching default to carry label/icon/sub forward
                $default = collect($this->defaultNotifications)
                    ->firstWhere('notif_key', $n['notif_key']) ?? [];

                NotificationPreference::updateOrCreate(
                    ['user_id' => $owner->id, 'notif_key' => $n['notif_key']],
                    [
                        'enabled' => $n['enabled'],
                        'icon'    => $default['icon']  ?? null,
                        'label'   => $default['label'] ?? $n['notif_key'],
                        'sub'     => $default['sub']   ?? '',
                    ]
                );
            }

            $notifs = NotificationPreference::where('user_id', $owner->id)->get();
            return $this->success('Notification preferences updated.', ['notifications' => $notifs]);
        } catch (\Exception $e) {
            return $this->exceptionError($e);
        }
    }
}
