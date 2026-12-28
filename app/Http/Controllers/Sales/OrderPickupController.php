<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\MarketplaceOrder;
use App\Models\OrderPickup;
use App\Models\OrderPickupPackage;
use App\Models\ShipmentOrderScan;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderPickupController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:draft,in_transit,handed_over'],
        ]);

        $pickups = OrderPickup::query()
            ->with('employee:id,name')
            ->withCount([
                'packages',
                'packages as exception_count' => fn ($query) => $query->where('status', 'exception'),
            ])
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['q'] ?? null, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('code', 'like', '%'.$search.'%')
                        ->orWhere('carrier_name', 'like', '%'.$search.'%')
                        ->orWhereHas('packages', fn ($packages) => $packages->where(fn ($package) => $package
                            ->where('order_no', 'like', '%'.$search.'%')
                            ->orWhere('package_code', 'like', '%'.$search.'%')
                            ->orWhere('shipment_code', 'like', '%'.$search.'%')));
                });
            })
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        $counts = OrderPickup::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return view('sales.order_pickups.index', compact('pickups', 'counts', 'filters'));
    }

    public function create(): View
    {
        $employees = User::query()->orderBy('name')->get(['id', 'name', 'employee_code']);

        return view('sales.order_pickups.create', compact('employees'));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'handoff_mode' => ['required', 'in:courier_pickup,employee_dropoff'],
            'employee_id' => ['required', 'exists:users,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $pickup = OrderPickup::create([
            ...$data,
            'code' => 'PU-'.now()->format('Ymd').'-'.strtoupper(bin2hex(random_bytes(3))),
            'status' => OrderPickup::DRAFT,
            'created_by' => $request->user()->id,
        ]);

        return redirect()->route('sales.order_pickups.show', $pickup)
            ->with('success', 'Sesi pickup dibuat. Mulai scan paket.');
    }

    public function show(OrderPickup $pickup): View
    {
        $pickup->load(['employee:id,name', 'creator:id,name', 'dispatcher:id,name', 'handoverUser:id,name']);
        $packages = $pickup->packages()->with([
            'scanner:id,name',
            'shipmentOrderScan.fulfillment.marketplaceOrder',
            'shipmentOrderScan.marketplaceOrders',
        ])->latest('id')->paginate(50);
        $summary = $this->summary($pickup);

        return view('sales.order_pickups.show', compact('pickup', 'packages', 'summary'));
    }

    public function proof(OrderPickup $pickup): StreamedResponse
    {
        abort_unless($pickup->proof_path && Storage::disk('local')->exists($pickup->proof_path), 404);

        return Storage::disk('local')->response($pickup->proof_path);
    }

    public function scan(Request $request, OrderPickup $pickup): JsonResponse|RedirectResponse
    {
        $data = $request->validate([
            'package_code' => ['required', 'string', 'max:200'],
            'order_no' => ['nullable', 'string', 'max:200'],
        ]);
        $packageCode = strtoupper(trim($data['package_code']));
        $orderNo = strtoupper(trim(($data['order_no'] ?? null) ?: $packageCode));
        $explicitOrderNo = filled($data['order_no'] ?? null);
        if ($packageCode === '' || $orderNo === '') {
            throw ValidationException::withMessages(['package_code' => 'Kode paket dan nomor order wajib diisi.']);
        }

        try {
            $package = DB::transaction(function () use ($pickup, $packageCode, $orderNo, $explicitOrderNo, $request) {
                $locked = OrderPickup::query()->lockForUpdate()->findOrFail($pickup->id);
                if ($locked->status !== OrderPickup::DRAFT) {
                    throw ValidationException::withMessages(['package_code' => 'Sesi sudah dibawa. Scan paket tidak dapat ditambah.']);
                }

                if (OrderPickupPackage::query()->where('package_code', $packageCode)->exists()) {
                    throw ValidationException::withMessages(['package_code' => 'Label paket ini sudah pernah discan di Pickup Order.']);
                }

                $candidates = ShipmentOrderScan::query()
                    ->with(['shipment.store', 'wave', 'fulfillment.marketplaceOrder', 'marketplaceOrders'])
                    ->where(function ($lookup) use ($orderNo, $packageCode, $explicitOrderNo) {
                        $lookup->where('order_no', $orderNo);
                        if (! $explicitOrderNo) {
                            $lookup->orWhereHas('marketplaceOrders', fn ($orders) => $orders->where('shipping_awb_no', $packageCode))
                                ->orWhereHas('fulfillment.marketplaceOrder', fn ($order) => $order->where('shipping_awb_no', $packageCode));
                        }
                    })
                    ->where('status', '!=', 'skip')
                    ->where(function ($query) {
                        $query->whereHas('shipment', fn ($shipment) => $shipment
                            ->where('status', 'posted')->whereNull('cancelled_at'))
                            ->orWhereHas('wave', fn ($wave) => $wave->where('status', 'posted'));
                    })
                    ->limit(2)->get();

                if ($candidates->isEmpty()) {
                    throw ValidationException::withMessages(['order_no' => 'Order belum ditemukan pada Shipment yang sudah diposting.']);
                }
                if ($candidates->count() > 1) {
                    throw ValidationException::withMessages(['order_no' => 'Order ada di beberapa Shipment. Periksa nomor order sebelum scan.']);
                }

                $scan = $candidates->first();
                if ($scan->shipment?->cancelled_at) {
                    throw ValidationException::withMessages(['order_no' => 'Shipment untuk order ini sudah dibatalkan.']);
                }

                $marketplaceOrders = $this->marketplaceOrdersForScan($scan);
                $cancelled = $marketplaceOrders->first(fn ($order) => $this->isCancelledMarketplaceOrder($order));
                if ($cancelled) {
                    throw ValidationException::withMessages(['order_no' => 'Order marketplace sudah dibatalkan. Paket tidak ditambahkan.']);
                }

                $carrier = $this->carrierForOrders($marketplaceOrders);
                if ($locked->carrier_name && $this->carrierKey($locked->carrier_name) !== $this->carrierKey($carrier)) {
                    throw ValidationException::withMessages([
                        'order_no' => 'Order ini memakai jasa kirim '.$carrier.'. Sesi pickup ini untuk '.$locked->carrier_name.'. Buat sesi terpisah.',
                    ]);
                }
                if (! $locked->carrier_name) {
                    $locked->update(['carrier_name' => $carrier]);
                }

                return $locked->packages()->create([
                    'shipment_order_scan_id' => $scan->id,
                    'package_code' => $packageCode,
                    'order_no' => $scan->order_no,
                    'shipment_code' => $scan->shipment->code,
                    'store_name' => $scan->shipment->store?->name,
                    'carrier_name' => $carrier,
                    'marketplace_status' => $marketplaceOrders->first()?->order_status ?: $marketplaceOrders->first()?->status,
                    'status' => 'ready',
                    'scanned_at' => now(),
                    'scanned_by' => $request->user()->id,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['package_code' => 'Label paket ini sudah pernah discan di Pickup Order.']);
        }

        if ($request->expectsJson()) {
            $package->load([
                'scanner:id,name',
                'shipmentOrderScan.fulfillment.marketplaceOrder',
                'shipmentOrderScan.marketplaceOrders',
            ]);

            return response()->json([
                'message' => 'Paket berhasil ditambahkan.',
                'html' => view('sales.order_pickups._package', ['package' => $package, 'pickup' => $pickup])->render(),
                'summary' => $this->summary($pickup),
                'carrier_name' => $pickup->fresh()->carrier_name,
            ], 201);
        }

        return back()->with('success', 'Paket '.$packageCode.' berhasil ditambahkan.');
    }

    public function destroyPackage(OrderPickup $pickup, OrderPickupPackage $package): RedirectResponse
    {
        $this->assertPackageBelongsToPickup($pickup, $package);
        DB::transaction(function () use ($pickup, $package) {
            $locked = OrderPickup::query()->lockForUpdate()->findOrFail($pickup->id);
            abort_unless($locked->status === OrderPickup::DRAFT, 409, 'Hanya paket pada sesi draft yang dapat dihapus.');
            $package->delete();
            if (! $locked->packages()->exists()) {
                $locked->update(['carrier_name' => null]);
            }
        });

        return back()->with('success', 'Paket dihapus dari sesi pickup.');
    }

    public function dispatch(Request $request, OrderPickup $pickup): RedirectResponse
    {
        DB::transaction(function () use ($pickup, $request) {
            $locked = OrderPickup::query()->lockForUpdate()->findOrFail($pickup->id);
            abort_unless($locked->status === OrderPickup::DRAFT, 409, 'Sesi sudah diberangkatkan.');
            abort_unless($locked->packages()->exists(), 422, 'Scan minimal satu paket dahulu.');
            $this->validateReadyPackages($locked);
            $locked->update([
                'status' => OrderPickup::IN_TRANSIT,
                'dispatched_at' => now(),
                'dispatched_by' => $request->user()->id,
            ]);
        });

        return back()->with('success', $pickup->handoff_mode === 'courier_pickup'
            ? 'Paket siap diserahkan kepada kurir.'
            : 'Paket ditandai dibawa oleh petugas.');
    }

    public function markException(Request $request, OrderPickup $pickup, OrderPickupPackage $package): RedirectResponse
    {
        $this->assertPackageBelongsToPickup($pickup, $package);
        $data = $request->validate(['exception_reason' => ['required', 'string', 'max:250']]);

        DB::transaction(function () use ($pickup, $package, $data) {
            $locked = OrderPickup::query()->lockForUpdate()->findOrFail($pickup->id);
            abort_unless($locked->status === OrderPickup::IN_TRANSIT, 409, 'Selisih hanya dapat dicatat sebelum serah terima selesai.');
            abort_unless($package->status === 'ready', 409, 'Paket ini sudah ditandai selisih.');
            $package->update(['status' => 'exception', 'exception_reason' => trim($data['exception_reason'])]);
        });

        return back()->with('success', 'Paket ditandai bermasalah.');
    }

    public function restorePackage(OrderPickup $pickup, OrderPickupPackage $package): RedirectResponse
    {
        $this->assertPackageBelongsToPickup($pickup, $package);
        DB::transaction(function () use ($pickup, $package) {
            $locked = OrderPickup::query()->lockForUpdate()->findOrFail($pickup->id);
            abort_unless($locked->status === OrderPickup::IN_TRANSIT, 409, 'Serah terima sudah selesai.');
            abort_unless($package->status === 'exception', 409, 'Paket ini belum ditandai selisih.');
            $package->update(['status' => 'ready', 'exception_reason' => null]);
        });

        return back()->with('success', 'Paket kembali ke daftar siap diserahkan.');
    }

    public function handover(Request $request, OrderPickup $pickup): RedirectResponse
    {
        $data = $request->validate([
            'receiver_name' => ['required', 'string', 'max:120'],
            'received_count' => ['required', 'integer', 'min:0'],
            'handover_note' => ['nullable', 'string', 'max:1000'],
            'proof' => ['nullable', 'image', 'max:5120'],
        ]);

        $proofPath = null;
        try {
            DB::transaction(function () use ($pickup, $request, $data, &$proofPath) {
                $locked = OrderPickup::query()->lockForUpdate()->findOrFail($pickup->id);
                abort_unless($locked->status === OrderPickup::IN_TRANSIT, 409, 'Sesi belum dibawa atau sudah selesai.');
                $readyCount = $locked->packages()->where('status', 'ready')->count();
                abort_unless($locked->packages()->exists(), 422, 'Sesi belum memiliki paket.');
                if ((int) $data['received_count'] !== $readyCount) {
                    throw ValidationException::withMessages([
                        'received_count' => 'Jumlah diterima harus '.$readyCount.'. Tandai paket yang tidak diterima sebagai selisih terlebih dahulu.',
                    ]);
                }
                $this->validateReadyPackages($locked);

                if ($request->hasFile('proof')) {
                    $proofPath = $request->file('proof')->store('order-pickups', 'local');
                }
                $locked->packages()->where('status', 'ready')->update(['status' => 'handed_over', 'updated_at' => now()]);
                $locked->update([
                    'status' => OrderPickup::HANDED_OVER,
                    'handed_over_at' => now(),
                    'handed_over_by' => $request->user()->id,
                    'receiver_name' => trim($data['receiver_name']),
                    'received_count' => $readyCount,
                    'handover_note' => $data['handover_note'] ?? null,
                    'proof_path' => $proofPath,
                ]);
            });
        } catch (\Throwable $e) {
            if ($proofPath) {
                Storage::disk('local')->delete($proofPath);
            }
            throw $e;
        }

        return back()->with('success', 'Serah terima tercatat untuk '.$data['received_count'].' paket.');
    }

    private function summary(OrderPickup $pickup): array
    {
        $counts = $pickup->packages()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'total' => (int) $counts->sum(),
            'ready' => (int) ($counts['ready'] ?? 0),
            'handed_over' => (int) ($counts['handed_over'] ?? 0),
            'exception' => (int) ($counts['exception'] ?? 0),
        ];
    }

    private function marketplaceOrdersForScan(ShipmentOrderScan $scan): Collection
    {
        $orders = $scan->marketplaceOrders;
        if ($scan->fulfillment?->marketplaceOrder) {
            $orders = $orders->push($scan->fulfillment->marketplaceOrder);
        }
        if ($orders->isNotEmpty()) {
            return $orders->unique('id')->values();
        }

        $number = strtoupper(trim($scan->order_no));
        $query = MarketplaceOrder::query();
        if ($scan->shipment?->store_id) {
            $query->where('store_id', $scan->shipment->store_id);
        }
        $matches = $query->where(function ($query) use ($number) {
            $query->where('channel_order_id', $number)
                ->orWhere('external_order_id', $number)
                ->orWhere('booking_sn', $number)
                ->orWhere('shipping_awb_no', $number);
        })->limit(2)->get();

        if ($matches->count() > 1) {
            throw ValidationException::withMessages([
                'order_no' => 'Order cocok dengan beberapa data marketplace. Tautkan order di Shipment dahulu.',
            ]);
        }

        return $matches;
    }

    private function carrierForOrders(Collection $orders): string
    {
        if ($orders->isEmpty()) {
            throw ValidationException::withMessages([
                'order_no' => 'Jasa kirim belum dapat ditemukan dari order. Sinkronkan atau tautkan order marketplace dahulu.',
            ]);
        }

        $carriers = $orders->map(function (MarketplaceOrder $order) {
            $name = trim((string) $order->shipping_carrier);
            if ($name === '') {
                $name = trim((string) $order->shipping_courier_code);
            }
            if ($name === '' || mb_strlen($name) > 120) {
                throw ValidationException::withMessages([
                    'order_no' => 'Jasa kirim pada order '.$order->external_order_id.' belum tersedia atau tidak valid.',
                ]);
            }

            return $name;
        });

        if ($carriers->map(fn ($name) => $this->carrierKey($name))->unique()->count() > 1) {
            throw ValidationException::withMessages([
                'order_no' => 'Order gabungan memiliki jasa kirim berbeda. Periksa tautan order sebelum pickup.',
            ]);
        }

        return $carriers->first();
    }

    private function carrierKey(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }

    private function validateReadyPackages(OrderPickup $pickup): void
    {
        $packages = $pickup->packages()->where('status', 'ready')->with([
            'shipmentOrderScan.shipment',
            'shipmentOrderScan.wave',
            'shipmentOrderScan.fulfillment.marketplaceOrder',
            'shipmentOrderScan.marketplaceOrders',
        ])->get();

        foreach ($packages as $package) {
            $scan = $package->shipmentOrderScan;
            $shipment = $scan?->shipment;
            if (! $scan || ! $shipment || $shipment->cancelled_at || $scan->status === 'skip'
                || ($shipment->status !== 'posted' && $scan->wave?->status !== 'posted')) {
                throw ValidationException::withMessages([
                    'packages' => 'Paket '.$package->package_code.' tidak lagi siap di Shipment. Periksa sebelum melanjutkan.',
                ]);
            }

            $orders = $this->marketplaceOrdersForScan($scan);
            if ($orders->contains(fn ($order) => $this->isCancelledMarketplaceOrder($order))) {
                throw ValidationException::withMessages([
                    'packages' => 'Order untuk paket '.$package->package_code.' sudah dibatalkan. Keluarkan atau tandai selisih dahulu.',
                ]);
            }
            $carrier = $this->carrierForOrders($orders);
            if ($this->carrierKey($pickup->carrier_name ?? '') !== $this->carrierKey($carrier)) {
                throw ValidationException::withMessages([
                    'packages' => 'Jasa kirim order untuk paket '.$package->package_code.' berubah menjadi '.$carrier.'. Periksa paket sebelum melanjutkan.',
                ]);
            }
        }
    }

    private function isCancelledMarketplaceOrder(MarketplaceOrder $order): bool
    {
        $cancelledStatuses = ['cancelled', 'canceled', 'cancel', 'dibatalkan'];

        return (bool) $order->cancelled_at
            || in_array(strtolower((string) $order->order_status), $cancelledStatuses, true)
            || in_array(strtolower((string) $order->status), $cancelledStatuses, true);
    }

    private function assertPackageBelongsToPickup(OrderPickup $pickup, OrderPickupPackage $package): void
    {
        abort_unless($package->order_pickup_id === $pickup->id, 404);
    }
}
