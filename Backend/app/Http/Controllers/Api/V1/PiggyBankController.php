<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PiggyBankDeposit;
use App\Models\User;
use App\Services\MoneyFormatter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PiggyBankController extends Controller
{
    public function index(Request $request, MoneyFormatter $money): JsonResponse
    {
        $user = $request->user();
        $month = $request->query('month', now()->format('Y-m'));
        [$year, $monthNum] = explode('-', $month);

        $startOfMonth = Carbon::createFromDate((int) $year, (int) $monthNum, 1)->startOfMonth();
        $endOfMonth = $startOfMonth->copy()->endOfMonth();

        // Calculate overall balance
        $depositsSum = (string) (PiggyBankDeposit::query()
            ->where('user_id', $user->id)
            ->where('type', 'deposit')
            ->sum('amount') ?: '0.00');

        $withdrawalsSum = (string) (PiggyBankDeposit::query()
            ->where('user_id', $user->id)
            ->whereIn('type', ['withdrawal', 'reset'])
            ->sum('amount') ?: '0.00');

        $totalBalance = bcsub($depositsSum, $withdrawalsSum, 2);
        if (bccomp($totalBalance, '0.00', 2) < 0) {
            $totalBalance = '0.00';
        }

        // Monthly Deposits
        $monthlyDeposits = PiggyBankDeposit::query()
            ->where('user_id', $user->id)
            ->whereBetween('occurred_at', [$startOfMonth, $endOfMonth])
            ->orderByDesc('occurred_at')
            ->get();

        $monthlySavedNum = (float) $monthlyDeposits->where('type', 'deposit')->sum('amount');
        $monthlyWithdrawnNum = (float) $monthlyDeposits->whereIn('type', ['withdrawal', 'reset'])->sum('amount');
        $monthlySaved = number_format($monthlySavedNum, 2, '.', '');
        $monthlyWithdrawn = number_format($monthlyWithdrawnNum, 2, '.', '');

        // Group deposits by day for calendar view
        $calendar = [];
        foreach ($monthlyDeposits as $deposit) {
            $dateStr = $deposit->occurred_at->format('Y-m-d');
            if (!isset($calendar[$dateStr])) {
                $calendar[$dateStr] = [
                    'date' => $dateStr,
                    'day' => $deposit->occurred_at->day,
                    'total_amount' => '0.00',
                    'count' => 0,
                    'items' => [],
                ];
            }

            if ($deposit->type === 'deposit') {
                $calendar[$dateStr]['total_amount'] = bcadd($calendar[$dateStr]['total_amount'], (string) $deposit->amount, 2);
            } else {
                $calendar[$dateStr]['total_amount'] = bcsub($calendar[$dateStr]['total_amount'], (string) $deposit->amount, 2);
            }

            $calendar[$dateStr]['count']++;
            $calendar[$dateStr]['items'][] = [
                'id' => $deposit->id,
                'amount' => (string) $deposit->amount,
                'formatted_amount' => $money->dop((string) $deposit->amount),
                'type' => $deposit->type,
                'note' => $deposit->note,
                'time' => $deposit->occurred_at->format('h:i A'),
            ];
        }

        return response()->json([
            'data' => [
                'total_balance' => (string) $totalBalance,
                'formatted_balance' => $money->dop((string) $totalBalance),
                'monthly_summary' => [
                    'month' => $month,
                    'total_saved' => (string) $monthlySaved,
                    'formatted_saved' => $money->dop((string) $monthlySaved),
                    'total_withdrawn' => (string) $monthlyWithdrawn,
                    'formatted_withdrawn' => $money->dop((string) $monthlyWithdrawn),
                    'deposit_count' => $monthlyDeposits->where('type', 'deposit')->count(),
                ],
                'calendar' => array_values($calendar),
                'history' => $monthlyDeposits->map(fn (PiggyBankDeposit $item) => [
                    'id' => $item->id,
                    'amount' => (string) $item->amount,
                    'formatted_amount' => $money->dop((string) $item->amount),
                    'type' => $item->type,
                    'note' => $item->note,
                    'occurred_at' => $item->occurred_at->toDateString(),
                    'time' => $item->occurred_at->format('h:i A'),
                ]),
            ],
        ]);
    }

    public function store(Request $request, MoneyFormatter $money): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'type' => ['required', 'string', 'in:deposit,withdrawal'],
            'note' => ['nullable', 'string', 'max:40'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        $user = $request->user();
        $type = $validated['type'];
        $amount = (string) $validated['amount'];

        if ($type === 'withdrawal') {
            $depositsSum = (string) (PiggyBankDeposit::query()->where('user_id', $user->id)->where('type', 'deposit')->sum('amount') ?: '0.00');
            $withdrawalsSum = (string) (PiggyBankDeposit::query()->where('user_id', $user->id)->whereIn('type', ['withdrawal', 'reset'])->sum('amount') ?: '0.00');
            $currentBal = bcsub($depositsSum, $withdrawalsSum, 2);

            if (bccomp($currentBal, $amount, 2) < 0) {
                throw ValidationException::withMessages([
                    'amount' => [sprintf('No tienes fondos suficientes en tu alcancía. Saldo disponible: RD$ %s', number_format((float) $currentBal, 2))],
                ]);
            }
        }

        $deposit = DB::transaction(function () use ($user, $validated, $amount, $type) {
            return PiggyBankDeposit::create([
                'user_id' => $user->id,
                'amount' => $amount,
                'type' => $type,
                'note' => $validated['note'] ?? null,
                'occurred_at' => isset($validated['occurred_at']) ? Carbon::parse($validated['occurred_at']) : now(),
            ]);
        });

        // Recalculate new total
        $depositsSum = (string) (PiggyBankDeposit::query()->where('user_id', $user->id)->where('type', 'deposit')->sum('amount') ?: '0.00');
        $withdrawalsSum = (string) (PiggyBankDeposit::query()->where('user_id', $user->id)->whereIn('type', ['withdrawal', 'reset'])->sum('amount') ?: '0.00');
        $newBalance = bcsub($depositsSum, $withdrawalsSum, 2);

        return response()->json([
            'data' => [
                'id' => $deposit->id,
                'amount' => (string) $deposit->amount,
                'formatted_amount' => $money->dop((string) $deposit->amount),
                'type' => $deposit->type,
                'note' => $deposit->note,
                'new_balance' => (string) $newBalance,
                'formatted_new_balance' => $money->dop((string) $newBalance),
            ],
        ], 201);
    }

    public function shared(Request $request, MoneyFormatter $money): JsonResponse
    {
        $user = $request->user();
        $code = $this->ensureShareCode($user);
        $partner = $this->getSharePartner($user);

        if (! $partner) {
            return response()->json(['data' => [
                'share_code' => $code,
                'partner' => null,
                'my_balance' => $this->piggyBalance($user->id),
                'combined_balance' => $this->piggyBalance($user->id),
                'formatted_my_balance' => $money->dop($this->piggyBalance($user->id)),
                'formatted_combined_balance' => $money->dop($this->piggyBalance($user->id)),
            ]]);
        }

        $myBalance = $this->piggyBalance($user->id);
        $partnerBalance = $this->piggyBalance($partner->id);
        $combined = bcadd($myBalance, $partnerBalance, 2);

        return response()->json(['data' => [
            'share_code' => $code,
            'partner' => ['id' => $partner->id, 'name' => $partner->name],
            'my_balance' => $myBalance,
            'partner_balance' => $partnerBalance,
            'combined_balance' => $combined,
            'formatted_my_balance' => $money->dop($myBalance),
            'formatted_partner_balance' => $money->dop($partnerBalance),
            'formatted_combined_balance' => $money->dop($combined),
        ]]);
    }

    public function connectShare(Request $request, MoneyFormatter $money): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'size:11'],
        ]);

        $user = $request->user();
        $code = strtoupper(trim($validated['code']));
        $partner = User::query()->where('piggy_share_code', $code)->first();

        if (! $partner) {
            throw ValidationException::withMessages(['code' => ['El código de ahorro compartido no existe.']]);
        }
        if ((int) $partner->id === (int) $user->id) {
            throw ValidationException::withMessages(['code' => ['No puedes vincular tu propia alcancía.']]);
        }

        DB::table('piggy_bank_shares')
            ->where('low_user_id', $user->id)->orWhere('high_user_id', $user->id)
            ->orWhere('low_user_id', $partner->id)->orWhere('high_user_id', $partner->id)
            ->delete();

        $lowId = min((int) $user->id, (int) $partner->id);
        $highId = max((int) $user->id, (int) $partner->id);
        DB::table('piggy_bank_shares')->insert([
            'low_user_id' => $lowId,
            'high_user_id' => $highId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->shared($request, $money);
    }

    public function disconnectShare(Request $request, MoneyFormatter $money): JsonResponse
    {
        $user = $request->user();
        DB::table('piggy_bank_shares')
            ->where('low_user_id', $user->id)->orWhere('high_user_id', $user->id)
            ->delete();

        return $this->shared($request, $money);
    }

    private function ensureShareCode(User $user): string
    {
        if ($user->piggy_share_code) {
            return $user->piggy_share_code;
        }

        do {
            $code = 'AH-' . strtoupper(Str::random(8));
        } while (User::query()->where('piggy_share_code', $code)->exists());

        $user->piggy_share_code = $code;
        $user->save();

        return $code;
    }

    private function getSharePartner(User $user): ?User
    {
        $share = DB::table('piggy_bank_shares')
            ->where('low_user_id', $user->id)->orWhere('high_user_id', $user->id)
            ->first();

        if (! $share) return null;

        $partnerId = (int) $share->low_user_id === (int) $user->id
            ? $share->high_user_id
            : $share->low_user_id;

        return User::query()->find($partnerId);
    }

    private function piggyBalance(int $userId): string
    {
        $deposits = (string) (PiggyBankDeposit::query()->where('user_id', $userId)->where('type', 'deposit')->sum('amount') ?: '0.00');
        $withdrawals = (string) (PiggyBankDeposit::query()->where('user_id', $userId)->whereIn('type', ['withdrawal', 'reset'])->sum('amount') ?: '0.00');
        $balance = bcsub($deposits, $withdrawals, 2);

        return bccomp($balance, '0.00', 2) < 0 ? '0.00' : $balance;
    }

    public function reset(Request $request, MoneyFormatter $money): JsonResponse
    {
        $user = $request->user();

        $depositsSum = (string) (PiggyBankDeposit::query()->where('user_id', $user->id)->where('type', 'deposit')->sum('amount') ?: '0.00');
        $withdrawalsSum = (string) (PiggyBankDeposit::query()->where('user_id', $user->id)->whereIn('type', ['withdrawal', 'reset'])->sum('amount') ?: '0.00');
        $currentBal = bcsub($depositsSum, $withdrawalsSum, 2);

        if (bccomp($currentBal, '0.00', 2) <= 0) {
            return response()->json([
                'data' => [
                    'message' => 'La alcancía ya se encuentra vacía.',
                    'new_balance' => '0.00',
                    'formatted_new_balance' => $money->dop('0.00'),
                ],
            ]);
        }

        PiggyBankDeposit::create([
            'user_id' => $user->id,
            'amount' => $currentBal,
            'type' => 'reset',
            'note' => 'Alcancía vaciada',
            'occurred_at' => now(),
        ]);

        return response()->json([
            'data' => [
                'message' => 'Alcancía vaciada con éxito.',
                'new_balance' => '0.00',
                'formatted_new_balance' => $money->dop('0.00'),
            ],
        ]);
    }
}
