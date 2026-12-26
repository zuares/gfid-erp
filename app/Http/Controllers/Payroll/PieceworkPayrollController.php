<?php

namespace App\Http\Controllers\Payroll;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\EmployeeLoan;
use App\Models\EmployeeLoanRepayment;
use App\Models\PieceworkPayrollLine;
use App\Models\PieceworkPayrollPeriod;
use App\Services\Payroll\DailyAttendanceBonusCalculator;
use App\Services\Payroll\PieceworkPayrollPostingService;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PieceworkPayrollController extends Controller
{
    /**
     * Mapping module -> generator + view folder + extra features
     */
    private function moduleConfig(string $module): array
    {
        $module = strtolower($module);

        $map = [
            'cutting' => [
                'label' => 'Cutting',
                'generator' => \App\Services\Payroll\CuttingPayrollGenerator::class,
                'views' => 'payroll.piecework', // ✅ PENTING
                'allow_slip_all' => false,
            ],
            'sewing' => [
                'label' => 'Sewing',
                'generator' => \App\Services\Payroll\SewingPayrollGenerator::class,
                'views' => 'payroll.piecework', // ✅ PENTING
                'allow_slip_all' => true,
            ],
            'daily' => [
                'label' => 'Harian',
                'generator' => \App\Services\Payroll\DailyPayrollGenerator::class,
                'views' => 'payroll.piecework',
                'allow_slip_all' => false,
            ],
        ];

        abort_unless(isset($map[$module]), 404);

        return $map[$module] + ['module' => $module];
    }

    private function moduleRoute(string $module, string $action, array $parameters = []): string
    {
        if ($module === 'daily') {
            unset($parameters['module']);

            return route("payroll.daily.{$action}", $parameters);
        }

        return route("payroll.piecework.{$action}", ['module' => $module] + $parameters);
    }

    /**
     * OVERVIEW: daftar periode cutting + sewing dalam satu halaman.
     */
    public function overview(Request $request): View
    {
        $module = strtolower((string) $request->input('module', 'all'));
        $allowedModules = ['all', 'cutting', 'sewing', 'daily'];
        $allowedStatuses = ['all', 'draft', 'final', 'paid'];
        $status = strtolower(trim((string) $request->input('status', 'draft')));
        $filterFrom = $request->filled('from')
            ? (string) $request->input('from')
            : '';
        $filterTo = $request->filled('to')
            ? (string) $request->input('to')
            : '';

        if ($filterFrom === '' && $filterTo === '') {
            $today = now();
            $filterFrom = $today->copy()->subDay()->toDateString();
            $filterTo = $today->toDateString();
        }

        if (! in_array($module, $allowedModules, true)) {
            $module = 'all';
        }

        if (! in_array($status, $allowedStatuses, true)) {
            $status = 'draft';
        }

        $query = PieceworkPayrollPeriod::query()
            ->withSum('lines as lines_total_qty', 'total_qty_ok')
            ->withSum('lines as lines_total_amount', 'amount')
            ->selectSub(
                PieceworkPayrollLine::query()
                    ->selectRaw('COUNT(DISTINCT employee_id)')
                    ->whereColumn('payroll_period_id', 'piecework_payroll_periods.id'),
                'operator_count'
            )
            ->orderByDesc('period_start')
            ->orderByDesc('id');

        if ($module !== 'all') {
            $query->where('module', $module);
        }

        if ($status === 'draft') {
            $query->where('status', 'draft');
        } elseif ($status === 'final') {
            // `posted` is kept here for periods created by the older payroll flow.
            $query->whereIn('status', ['final', 'posted']);
        } elseif ($status === 'paid') {
            $query->whereNotNull('paid_at');
        }

        if ($filterFrom !== '' && $filterTo !== '') {
            $query->whereDate('period_start', '<=', $filterTo)
                ->whereDate('period_end', '>=', $filterFrom);
        } elseif ($filterFrom !== '') {
            $query->whereDate('period_end', '>=', $filterFrom);
        } elseif ($filterTo !== '') {
            $query->whereDate('period_start', '<=', $filterTo);
        }

        $filteredPeriods = (clone $query)->get();
        if ($module === 'all' || $module === 'daily') {
            $filteredPeriods->each(function (PieceworkPayrollPeriod $period): void {
                if ($period->module !== 'daily') {
                    return;
                }

                $period->lines_total_amount = round(
                    (float) $period->lines_total_amount
                    + (float) DailyAttendanceBonusCalculator::forPeriod($period)->sum('bonus_amount'),
                    2
                );
            });
        }
        $periods = $query->paginate(15)->withQueryString();
        if ($module === 'all' || $module === 'daily') {
            $periods->getCollection()->each(function (PieceworkPayrollPeriod $period): void {
                if ($period->module !== 'daily') {
                    return;
                }

                $period->lines_total_amount = round(
                    (float) $period->lines_total_amount
                    + (float) DailyAttendanceBonusCalculator::forPeriod($period)->sum('bonus_amount'),
                    2
                );
            });
        }
        $kpis = [
            'period_count' => $filteredPeriods->count(),
            'total_qty' => (float) $filteredPeriods->sum('lines_total_qty'),
            'total_amount' => (float) $filteredPeriods->sum('lines_total_amount'),
            'paid_count' => $filteredPeriods->whereNotNull('paid_at')->count(),
        ];

        return view('payroll.piecework.overview', [
            'module' => $module,
            'periods' => $periods,
            'status' => $status,
            'filterFrom' => $filterFrom,
            'filterTo' => $filterTo,
            'kpis' => $kpis,
        ]);
    }

    /**
     * STORE OVERVIEW: generate periode dari form gabungan.
     */
    public function storeOverview(Request $request): RedirectResponse
    {
        $request->validate([
            'module' => ['required', 'in:cutting,sewing,daily'],
        ], [
            'module.required' => 'Modul payroll wajib dipilih.',
            'module.in' => 'Modul payroll tidak valid.',
        ]);

        if ($request->input('module') === 'daily' && ! $this->dailyPayrollSchemaReady()) {
            return back()
                ->withInput()
                ->with('error', 'Fitur payroll harian belum siap di server. Jalankan migration database terlebih dahulu.');
        }

        return $this->store($request, (string) $request->input('module'), true);
    }

    private function dailyPayrollSchemaReady(): bool
    {
        return Schema::hasColumn('employees', 'daily_rate')
            && Schema::hasColumn('piecework_payroll_lines', 'work_date')
            && Schema::hasColumn('piecework_payroll_lines', 'attendance_status')
            && Schema::hasColumn('piecework_payroll_lines', 'attendance_factor')
            && Schema::hasColumn('piecework_payroll_lines', 'rate_per_day');
    }

    /**
     * INDEX: daftar periode
     */
    public function index(Request $request, string $module): View
    {
        $cfg = $this->moduleConfig($module);

        $query = PieceworkPayrollPeriod::query()
            ->where('module', $cfg['module'])
            ->orderByDesc('period_start');

        if ($request->filled('from') && $request->filled('to')) {
            $query->whereDate('period_start', '<=', $request->input('to'))
                ->whereDate('period_end', '>=', $request->input('from'));
        } elseif ($request->filled('from')) {
            $query->whereDate('period_end', '>=', $request->input('from'));
        } elseif ($request->filled('to')) {
            $query->whereDate('period_start', '<=', $request->input('to'));
        }

        $periods = $query->paginate(15)->withQueryString();

        return view("{$cfg['views']}.index", [
            'module' => $cfg['module'],
            'moduleLabel' => $cfg['label'],
            'periods' => $periods,
        ]);
    }

    /**
     * CREATE: form pilih periode
     */
    public function create(Request $request, string $module): View
    {
        $cfg = $this->moduleConfig($module);

        $defaultEnd = Carbon::today();
        $defaultStart = (clone $defaultEnd)->subDays(6);

        return view("{$cfg['views']}.create", [
            'module' => $cfg['module'],
            'moduleLabel' => $cfg['label'],
            'defaultStart' => $defaultStart->toDateString(),
            'defaultEnd' => $defaultEnd->toDateString(),
        ]);
    }

    /**
     * STORE: generate (draft) untuk periode start/end
     * - kalau existing draft: regenerate in-place
     * - kalau existing final: blok
     */
    public function store(Request $request, string $module, bool $returnToOverview = false): RedirectResponse
    {
        $cfg = $this->moduleConfig($module);

        $data = $request->validate([
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
        ], [
            'period_start.required' => 'Tanggal awal periode wajib diisi.',
            'period_end.required' => 'Tanggal akhir periode wajib diisi.',
            'period_end.after_or_equal' => 'Tanggal akhir tidak boleh lebih awal dari tanggal awal.',
        ]);

        $existing = PieceworkPayrollPeriod::query()
            ->where('module', $cfg['module'])
            ->whereDate('period_start', $data['period_start'])
            ->whereDate('period_end', $data['period_end'])
            ->first();

        if ($existing && $existing->isFinalized()) {
            $redirect = $returnToOverview
                ? redirect()->route('payroll.piecework.overview', ['module' => $cfg['module']])
                : redirect()->to($this->moduleRoute($cfg['module'], 'show', ['period' => $existing]));

            return $redirect
                ->with('error', "Periode payroll {$cfg['label']} ini sudah FINAL, tidak bisa digenerate ulang.");
        }

        $generatorClass = $cfg['generator'];

        /** @var \App\Models\PieceworkPayrollPeriod $period */
        try {
            $period = $generatorClass::generate(
                periodStart: $data['period_start'],
                periodEnd: $data['period_end'],
                createdByUserId: Auth::id(),
                existingPeriod: $existing // boleh null, generator kamu sudah support ini di cutting & sewing (pastikan sewing juga)
            );
        } catch (\RuntimeException $e) {
            return back()
                ->withInput()
                ->with('error', $e->getMessage());
        }

        $message = $existing
        ? "Payroll {$cfg['label']} periode ".id_date($period->period_start).' s/d '.id_date($period->period_end).' berhasil di-UPDATE (regenerate).'
        : "Payroll {$cfg['label']} berhasil digenerate untuk periode ".id_date($period->period_start).' s/d '.id_date($period->period_end).'.';

        if ($returnToOverview) {
            return redirect()
                ->route('payroll.piecework.overview', ['module' => $cfg['module']])
                ->with('status', $message);
        }

        return redirect()->to($this->moduleRoute($cfg['module'], 'show', ['period' => $period]))
            ->with('status', $message);
    }

    /**
     * SHOW: detail periode + summary
     */
    public function show(string $module, PieceworkPayrollPeriod $period): View
    {
        $cfg = $this->moduleConfig($module);
        abort_unless($period->module === $cfg['module'], 404);

        $lines = PieceworkPayrollLine::query()
            ->with(['employee', 'category', 'item'])
            ->where('payroll_period_id', $period->id)
            ->when($cfg['module'] === 'daily', function ($query) {
                return $query->orderBy('work_date')->orderBy('employee_id');
            }, function ($query) {
                return $query->orderBy('employee_id')
                    ->orderBy('item_category_id')
                    ->orderBy('item_id');
            })
            ->get();

        $attendanceBonuses = DailyAttendanceBonusCalculator::forPeriod($period)
            ->map(function (array $bonus) use ($lines): array {
                $employee = $lines->firstWhere('employee_id', $bonus['employee_id'])?->employee;
                $bonus['employee_name'] = $employee?->name ?? '-';

                return $bonus;
            });
        $attendanceBonusesByEmployee = $attendanceBonuses->keyBy('employee_id');

        $summaryByEmployee = $lines
            ->groupBy('employee_id')
            ->map(function ($group) {
                $employee = $group->first()->employee;

                return [
                    'employee_id' => $employee?->id,
                    'employee_name' => $employee?->name ?? '-',
                    'total_qty' => (float) $group->sum('total_qty_ok'),
                    'total_amount' => (float) $group->sum('amount'),
                ];
            })
            ->values();

        $summaryByCategory = collect();
        if ($cfg['module'] !== 'daily') {
            $summaryByCategory = $lines
                ->groupBy('item_category_id')
                ->map(function ($group) {
                    $category = $group->first()->category;

                    return [
                        'category_id' => $category?->id,
                        'category_code' => $category?->code,
                        'category_name' => $category?->name,
                        'total_qty' => (float) $group->sum('total_qty_ok'),
                        'total_amount' => (float) $group->sum('amount'),
                    ];
                })
                ->sortBy(fn (array $row) => mb_strtolower((string) ($row['category_name'] ?: $row['category_code'] ?: 'Tanpa Kategori')))
                ->values();
        }

        $grandTotalQty = (float) $lines->sum('total_qty_ok');
        $grandTotalAmount = (float) $lines->sum('amount');
        $periodDays = Carbon::parse($period->period_start)
            ->diffInDays(Carbon::parse($period->period_end)) + 1;
        $averageDailyAmount = $periodDays > 0 ? $grandTotalAmount / $periodDays : 0.0;

        if ($cfg['module'] === 'daily') {
            $summaryByEmployee = $lines
                ->groupBy('employee_id')
                ->map(function ($group) {
                    $employee = $group->first()->employee;

                    return [
                        'employee_id' => $employee?->id,
                        'employee_name' => $employee?->name ?? '-',
                        'total_qty' => (float) $group->sum('attendance_factor'),
                        'present_count' => $group->where('attendance_status', 'hadir')->count(),
                        'holiday_count' => $group->where('attendance_status', 'libur')->count(),
                        'attendance_bonus' => 0.0,
                        'total_amount' => (float) $group->sum('amount'),
                    ];
                })
                ->map(function (array $summary) use ($attendanceBonusesByEmployee): array {
                    $bonus = $attendanceBonusesByEmployee->get($summary['employee_id']);
                    $summary['attendance_bonus'] = (float) ($bonus['bonus_amount'] ?? 0);
                    $summary['total_amount'] = round($summary['total_amount'] + $summary['attendance_bonus'], 2);

                    return $summary;
                })
                ->values();

            $grandTotalQty = (float) $lines->sum('attendance_factor');
            $grandTotalAmount = round((float) $lines->sum('amount') + (float) $attendanceBonuses->sum('bonus_amount'), 2);
        }

        $cashAccounts = Account::query()
            ->where('is_cash', true)
            ->where('is_active', true)
            ->orderBy('code')
            ->get();

        $employeeIds = $lines->pluck('employee_id')->filter()->unique()->values();
        $employeeLoansByEmployee = EmployeeLoan::query()
            ->with('employee')
            ->withSum(['repayments as posted_repayment_amount' => fn ($query) => $query->where('status', 'posted')], 'amount')
            ->whereIn('employee_id', $employeeIds)
            ->whereIn('status', ['posted', 'settled'])
            ->get()
            ->filter(fn (EmployeeLoan $loan) => $loan->outstanding_amount > 0.009)
            ->groupBy('employee_id');

        return view("{$cfg['views']}.show", [
            'module' => $cfg['module'],
            'moduleLabel' => $cfg['label'],
            'period' => $period,
            'lines' => $lines,
            'summaryByEmployee' => $summaryByEmployee,
            'summaryByCategory' => $summaryByCategory,
            'grandTotalQty' => $grandTotalQty,
            'grandTotalAmount' => $grandTotalAmount,
            'periodDays' => $periodDays,
            'averageDailyAmount' => $averageDailyAmount,
            'cashAccounts' => $cashAccounts,
            'employeeLoansByEmployee' => $employeeLoansByEmployee,
            'attendanceBonuses' => $attendanceBonuses,
            'allowSlipAll' => (bool) $cfg['allow_slip_all'],
            'standalonePayroll' => app(\App\Services\Accounting\StandalonePayrollPostingService::class)->status($period),
        ]);
    }

    /**
     * Update kehadiran satu baris payroll harian.
     */
    public function updateDailyLine(Request $request, string $module, PieceworkPayrollPeriod $period, PieceworkPayrollLine $line): RedirectResponse|JsonResponse
    {
        $cfg = $this->moduleConfig($module);
        abort_unless($cfg['module'] === 'daily', 404);
        abort_unless((int) $line->payroll_period_id === (int) $period->id, 404);

        if ($period->isFinalized() || $period->paid_at) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Payroll harian yang sudah FINAL atau dibayar tidak bisa diubah.',
                ], 422);
            }

            return back()->with('error', 'Payroll harian yang sudah FINAL atau dibayar tidak bisa diubah.');
        }

        $data = $request->validate([
            'attendance_status' => ['required', 'in:pending,hadir,setengah_hari,izin,sakit,libur'],
        ]);

        $factor = match ($data['attendance_status']) {
            'hadir' => 1.0,
            'setengah_hari' => 0.5,
            default => 0.0,
        };
        $rate = round((float) ($line->rate_per_day ?: $line->rate_per_pcs), 2);
        $amount = round($factor * $rate, 2);

        $result = DB::transaction(function () use ($period, $line, $data, $factor, $rate, $amount): array {
            $lockedPeriod = PieceworkPayrollPeriod::query()
                ->lockForUpdate()
                ->findOrFail($period->id);
            $lockedLine = PieceworkPayrollLine::query()
                ->where('payroll_period_id', $lockedPeriod->id)
                ->lockForUpdate()
                ->findOrFail($line->id);

            $lockedLine->forceFill([
                'attendance_status' => $data['attendance_status'],
                'attendance_factor' => $factor,
                'rate_per_day' => $rate,
                'rate_per_pcs' => $rate,
                'total_qty_ok' => $factor,
                'amount' => $amount,
            ])->save();

            $lockedPeriod->forceFill([
                'total_amount' => $lockedPeriod->lines()->sum('amount'),
            ])->save();

            $periodTotalAmount = round(
                (float) $lockedPeriod->lines()->sum('amount')
                + (float) DailyAttendanceBonusCalculator::forPeriod($lockedPeriod)->sum('bonus_amount'),
                2
            );

            return [
                'line' => $lockedLine->fresh(),
                'period_total_amount' => $periodTotalAmount,
            ];
        });

        if ($request->expectsJson()) {
            /** @var PieceworkPayrollLine $updatedLine */
            $updatedLine = $result['line'];

            return response()->json([
                'message' => 'Kehadiran payroll harian berhasil disimpan.',
                'line' => [
                    'id' => (int) $updatedLine->id,
                    'attendance_status' => $updatedLine->attendance_status,
                    'amount' => (float) $updatedLine->amount,
                ],
                'period_total_amount' => (float) $result['period_total_amount'],
            ]);
        }

        return back()->with('status', 'Kehadiran payroll harian berhasil disimpan.');
    }

    public function dailyIndex(Request $request): View
    {
        return $this->index($request, 'daily');
    }

    public function dailyCreate(Request $request): View
    {
        return $this->create($request, 'daily');
    }

    public function dailyStore(Request $request): RedirectResponse
    {
        if (! $this->dailyPayrollSchemaReady()) {
            return back()
                ->withInput()
                ->with('error', 'Fitur payroll harian belum siap di server. Jalankan migration database terlebih dahulu.');
        }

        return $this->store($request, 'daily');
    }

    public function dailyShow(PieceworkPayrollPeriod $period): View
    {
        return $this->show('daily', $period);
    }

    public function dailySlip(PieceworkPayrollPeriod $period, int $employeeId): RedirectResponse
    {
        return redirect()->route('payroll.daily.slip_preview', [
            'period' => $period,
            'employee' => $employeeId,
        ]);
    }

    public function dailySlipPreview(PieceworkPayrollPeriod $period, int $employeeId): View
    {
        return $this->slip('daily', $period, $employeeId);
    }

    public function dailyDestroy(PieceworkPayrollPeriod $period): RedirectResponse
    {
        return $this->destroy('daily', $period);
    }

    public function dailyFinalize(PieceworkPayrollPeriod $period, PieceworkPayrollPostingService $svc): RedirectResponse
    {
        return $this->finalize('daily', $period, $svc);
    }

    public function dailyUnpost(PieceworkPayrollPeriod $period, PieceworkPayrollPostingService $svc): RedirectResponse
    {
        return $this->unpost('daily', $period, $svc);
    }

    public function dailyPay(Request $request, PieceworkPayrollPeriod $period, PieceworkPayrollPostingService $svc): RedirectResponse
    {
        return $this->pay($request, 'daily', $period, $svc);
    }

    public function dailyRegenerate(PieceworkPayrollPeriod $period): RedirectResponse
    {
        return $this->regenerate('daily', $period);
    }

    public function dailyLineUpdate(Request $request, PieceworkPayrollPeriod $period, PieceworkPayrollLine $line): RedirectResponse|JsonResponse
    {
        return $this->updateDailyLine($request, 'daily', $period, $line);
    }

    /**
     * SLIP per employee
     */
    public function slip(string $module, PieceworkPayrollPeriod $period, int $employeeId): View
    {
        $cfg = $this->moduleConfig($module);
        abort_unless($period->module === $cfg['module'], 404);

        $lines = PieceworkPayrollLine::query()
            ->with(['employee', 'category', 'item'])
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $employeeId)
            ->when($cfg['module'] === 'daily', function ($query) {
                return $query->orderBy('work_date');
            }, function ($query) {
                return $query->orderBy('work_date')
                    ->orderBy('item_category_id')
                    ->orderBy('item_id');
            })
            ->get();

        abort_if($lines->isEmpty(), 404, 'Operator tidak memiliki data pada periode ini.');

        $employee = $lines->first()->employee;
        $operatorOptions = PieceworkPayrollLine::query()
            ->with('employee')
            ->where('payroll_period_id', $period->id)
            ->select('employee_id')
            ->distinct()
            ->get()
            ->sortBy(fn (PieceworkPayrollLine $line) => mb_strtolower((string) ($line->employee?->name ?? '')))
            ->values();

        $totalQty = (float) $lines->sum('total_qty_ok');
        $totalAmount = (float) $lines->sum('amount');
        $attendanceBonus = DailyAttendanceBonusCalculator::forPeriod($period)
            ->firstWhere('employee_id', (int) $employeeId);
        $attendanceBonusAmount = (float) ($attendanceBonus['bonus_amount'] ?? 0);
        if ($cfg['module'] === 'daily') {
            $totalAmount = round($totalAmount + $attendanceBonusAmount, 2);
        }

        $employeeLoans = EmployeeLoan::query()
            ->withSum(['repayments as posted_repayment_amount' => fn ($query) => $query->where('status', 'posted')], 'amount')
            ->where('employee_id', $employeeId)
            ->whereIn('status', ['posted', 'settled'])
            ->get();
        $loanPayments = EmployeeLoanRepayment::query()
            ->where('source_type', EmployeeLoanRepayment::SOURCE_PAYROLL_DEDUCTION)
            ->where('source_id', $period->id)
            ->where('status', 'posted')
            ->whereIn('employee_loan_id', $employeeLoans->pluck('id'))
            ->get()
            ->groupBy('employee_loan_id');
        $employeeLoans = $employeeLoans
            ->filter(fn (EmployeeLoan $loan) => $loan->outstanding_amount > 0.009 || $loanPayments->has($loan->id))
            ->values();
        $loanPaymentTotal = (float) $loanPayments->flatten(1)->sum('amount');

        return view("{$cfg['views']}.slip", [
            'module' => $cfg['module'],
            'moduleLabel' => $cfg['label'],
            'period' => $period,
            'employee' => $employee,
            'operatorOptions' => $operatorOptions,
            'lines' => $lines,
            'totalQty' => $totalQty,
            'totalAmount' => $totalAmount,
            'attendanceBonus' => $attendanceBonus,
            'attendanceBonusAmount' => $attendanceBonusAmount,
            'employeeLoans' => $employeeLoans,
            'loanPayments' => $loanPayments,
            'loanPaymentTotal' => $loanPaymentTotal,
        ]);
    }

    /**
     * SLIP ALL (khusus module yang allow)
     */
    public function slipAll(string $module, PieceworkPayrollPeriod $period): View
    {
        $cfg = $this->moduleConfig($module);
        abort_unless($cfg['allow_slip_all'], 404);
        abort_unless($period->module === $cfg['module'], 404);

        $lines = PieceworkPayrollLine::query()
            ->with(['employee', 'category', 'item'])
            ->where('payroll_period_id', $period->id)
            ->orderBy('employee_id')
            ->orderBy('item_category_id')
            ->orderBy('item_id')
            ->get();

        abort_if($lines->isEmpty(), 404, 'Tidak ada data payroll untuk periode ini.');

        $byEmployee = $lines
            ->groupBy('employee_id')
            ->map(function ($group) {
                $employee = $group->first()->employee;

                return [
                    'employee' => $employee,
                    'lines' => $group,
                    'total_qty' => (float) $group->sum('total_qty_ok'),
                    'total_amount' => (float) $group->sum('amount'),
                ];
            });

        $grandTotalQty = (float) $lines->sum('total_qty_ok');
        $grandTotalAmount = (float) $lines->sum('amount');

        return view("{$cfg['views']}.slip_all", [
            'module' => $cfg['module'],
            'moduleLabel' => $cfg['label'],
            'period' => $period,
            'byEmployee' => $byEmployee,
            'grandTotalQty' => $grandTotalQty,
            'grandTotalAmount' => $grandTotalAmount,
        ]);
    }

    /**
     * FINALIZE: rekonsiliasi WIP (borongan) atau Beban Operasional (harian) dan Hutang.
     */
    public function finalize(string $module, PieceworkPayrollPeriod $period, PieceworkPayrollPostingService $svc): RedirectResponse
    {
        $cfg = $this->moduleConfig($module);
        abort_unless($period->module === $cfg['module'], 404);

        if ($cfg['module'] === 'daily' && $period->lines()->where('attendance_status', 'pending')->exists()) {
            return redirect()
                ->to($this->moduleRoute($cfg['module'], 'show', ['period' => $period]))
                ->with('error', 'Lengkapi status kehadiran payroll harian sebelum difinalkan.');
        }

        try {
            $svc->finalize($period);
            $finalizeMessage = $cfg['module'] === 'daily'
                ? 'Biaya Operasional + Hutang dicatat'
                : 'Selisih WIP + Hutang direkonsiliasi';

            return redirect()
                ->to($this->moduleRoute($cfg['module'], 'show', ['period' => $period]))
                ->with('status', "Periode payroll {$cfg['label']} berhasil difinalkan ({$finalizeMessage}).");
        } catch (\Throwable $e) {
            return redirect()
                ->to($this->moduleRoute($cfg['module'], 'show', ['period' => $period]))
                ->with('error', $e->getMessage());
        }
    }

    /**
     * UNPOST: kembalikan payroll FINAL ke DRAFT dan void jurnal accrual-nya.
     */
    public function unpost(string $module, PieceworkPayrollPeriod $period, PieceworkPayrollPostingService $svc): RedirectResponse
    {
        $cfg = $this->moduleConfig($module);
        abort_unless($period->module === $cfg['module'], 404);

        try {
            $svc->unpost($period);

            return redirect()
                ->to($this->moduleRoute($cfg['module'], 'show', ['period' => $period]))
                ->with('status', "Periode payroll {$cfg['label']} berhasil di-unpost dan dikembalikan ke DRAFT.");
        } catch (\Throwable $e) {
            return redirect()
                ->to($this->moduleRoute($cfg['module'], 'show', ['period' => $period]))
                ->with('error', $e->getMessage());
        }
    }

    /**
     * PAY: Dr Hutang Upah Borongan, Cr Kas/Bank
     */
    public function pay(Request $request, string $module, PieceworkPayrollPeriod $period, PieceworkPayrollPostingService $svc): RedirectResponse
    {
        $cfg = $this->moduleConfig($module);
        abort_unless($period->module === $cfg['module'], 404);

        $data = $request->validate([
            'paid_from_account_id' => ['required', 'integer', 'exists:accounts,id'],
            'loan_deductions' => ['nullable', 'array'],
            'loan_deductions.*' => ['nullable', 'numeric', 'min:0'],
            'attendance_bonus_destinations' => ['nullable', 'array'],
            'attendance_bonus_destinations.*' => ['required', 'in:savings,paid'],
        ]);

        try {
            $svc->pay(
                $period,
                (int) $data['paid_from_account_id'],
                $data['loan_deductions'] ?? [],
                $data['attendance_bonus_destinations'] ?? [],
            );

            return redirect()
                ->to($this->moduleRoute($cfg['module'], 'show', ['period' => $period]))
                ->with('status', "Pembayaran payroll {$cfg['label']} berhasil dicatat (Hutang dilunasi).");
        } catch (\Throwable $e) {
            return redirect()
                ->to($this->moduleRoute($cfg['module'], 'show', ['period' => $period]))
                ->with('error', $e->getMessage());
        }
    }

    /**
     * REGENERATE: hitung ulang in-place (hanya jika belum final)
     */
    public function regenerate(string $module, PieceworkPayrollPeriod $period): RedirectResponse
    {
        $cfg = $this->moduleConfig($module);
        abort_unless($period->module === $cfg['module'], 404);

        if ($period->isFinalized()) {
            return redirect()
                ->to($this->moduleRoute($cfg['module'], 'show', ['period' => $period]))
                ->with('error', 'Periode yang sudah FINAL tidak boleh digenerate ulang.');
        }

        $generatorClass = $cfg['generator'];

        $period = $generatorClass::generate(
            periodStart: $period->period_start,
            periodEnd: $period->period_end,
            createdByUserId: Auth::id(),
            existingPeriod: $period, // in-place
        );

        return redirect()
            ->to($this->moduleRoute($cfg['module'], 'show', ['period' => $period]))
            ->with('status', "Payroll {$cfg['label']} berhasil digenerate ulang.");
    }

    /**
     * DESTROY: hapus periode payroll yang masih draft beserta detailnya.
     */
    public function destroy(string $module, PieceworkPayrollPeriod $period): RedirectResponse
    {
        $cfg = $this->moduleConfig($module);
        abort_unless($period->module === $cfg['module'], 404);

        if (
            $period->status !== 'draft'
            || $period->paid_at
            || $period->finalized_at
            || $period->accrual_journal_id
            || $period->payment_journal_id
        ) {
            return redirect()
                ->route('payroll.piecework.overview', ['module' => $cfg['module']])
                ->with('error', 'Payroll yang sudah FINAL atau memiliki pencatatan akuntansi tidak bisa dihapus.');
        }

        DB::transaction(function () use ($period): void {
            $period->lines()->delete();
            $period->delete();
        });

        return redirect()
            ->route('payroll.piecework.overview', ['module' => $cfg['module']])
            ->with('status', "Payroll {$cfg['label']} periode ".id_date($period->period_start).' s/d '.id_date($period->period_end).' berhasil dihapus.');
    }
}
