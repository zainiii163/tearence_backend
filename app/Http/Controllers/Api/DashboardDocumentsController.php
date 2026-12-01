<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\VerifiedPaymentReference;
use App\Services\BusinessFinanceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DashboardDocumentsController extends Controller
{
    private function customer(): Customer
    {
        $customer = auth('api')->user();
        abort_unless($customer instanceof Customer, 401);

        return $customer;
    }

    public function index(Request $request)
    {
        $request->validate(['kind' => 'nullable|in:invoices,payments', 'per_page' => 'nullable|integer|min:1|max:100']);
        $id = $this->customer()->customer_id;
        $query = $request->query('kind') === 'payments'
            ? VerifiedPaymentReference::where('user_id', $id)->where('status', 'completed')
            : DB::table('dashboard_invoices')->where('customer_id', $id);

        return response()->json(['success' => true, 'data' => $query->orderByDesc('id')->paginate($request->integer('per_page', 20))]);
    }

    public function store(Request $request)
    {
        $customer = $this->customer();
        $data = $request->validate([
            'issuer_name' => 'required|string|max:255',
            'recipient_name' => 'required|string|max:255',
            'recipient_email' => 'nullable|email|max:255',
            'currency' => 'required|string|size:3|alpha',
            'due_date' => 'nullable|date',
            'notes' => 'nullable|string|max:3000',
            'items' => 'required|array|min:1|max:100',
            'items.*.description' => 'required|string|max:500',
            'items.*.quantity' => 'required|integer|min:1|max:100000',
            'items.*.unit_price' => 'required|numeric|min:0|max:99999999',
        ]);
        $cents = 0;
        foreach ($data['items'] as &$item) {
            $unit = (int) round($item['unit_price'] * 100);
            $item['unit_price'] = $unit / 100;
            $cents += $unit * $item['quantity'];
        }
        abort_if($cents > 999999999999, 422, 'Invoice total is too large.');
        $data['items'] = json_encode($data['items']);
        $data['currency'] = strtoupper($data['currency']);
        $data['total'] = $cents / 100;
        $data['number'] = 'INV-'.strtoupper((string) Str::ulid());
        $data['customer_id'] = $customer->customer_id;
        $data['status'] = 'issued';
        $data['created_at'] = $data['updated_at'] = now();
        $id = DB::table('dashboard_invoices')->insertGetId($data);

        return response()->json(['success' => true, 'data' => DB::table('dashboard_invoices')->find($id)], 201);
    }

    public function recordPayment(int $id)
    {
        $customer = $this->customer();
        $query = DB::table('dashboard_invoices')->where('customer_id', $customer->customer_id)->where('id', $id);
        abort_unless((clone $query)->exists(), 404);
        $query->where('status', 'issued')->update(['status' => 'paid', 'paid_at' => now(), 'updated_at' => now()]);

        return response()->json(['success' => true]);
    }

    public function download(Request $request, string $kind, int $id)
    {
        $request->validate(['receipt' => 'nullable|boolean']);
        $customer = $this->customer();
        if ($kind === 'payments') {
            $p = VerifiedPaymentReference::where('user_id', $customer->customer_id)->where('status', 'completed')->findOrFail($id);
            $document = [
                'number' => 'WWA-'.$p->id, 'issuer_name' => 'Worldwide Adverts',
                'recipient_name' => trim($customer->first_name.' '.$customer->last_name) ?: $customer->email,
                'recipient_email' => $customer->email, 'currency' => $p->currency, 'total' => $p->amount,
                'items' => [['description' => ucwords(str_replace('_', ' ', $p->purchase_type ?: 'WWA payment')), 'quantity' => 1, 'unit_price' => $p->amount]],
                'created_at' => $p->verified_at, 'paid_at' => $p->verified_at, 'due_date' => null,
                'reference' => $p->payment_id, 'notes' => null, 'status' => 'paid',
            ];
        } else {
            $row = DB::table('dashboard_invoices')->where('customer_id', $customer->customer_id)->where('id', $id)->first();
            abort_unless($row, 404);
            $document = (array) $row;
            $document['items'] = json_decode($row->items, true);
        }
        $receipt = $request->boolean('receipt');
        abort_if($receipt && $document['status'] !== 'paid', 422, 'A receipt is available after payment is recorded.');

        return response()->view('dashboard.finance-document', ['document' => $document, 'receipt' => $receipt])
            ->header('Content-Disposition', 'attachment; filename="'.$document['number'].($receipt ? '-receipt' : '-invoice').'.html"')
            ->header('Cache-Control', 'private, no-store');
    }

    public function csv(Request $request, BusinessFinanceService $finance)
    {
        $request->validate(['period' => 'nullable|in:'.implode(',', BusinessFinanceService::PERIODS), 'category' => 'nullable|string|max:64', 'kind' => 'nullable|in:transactions,invoices,payments']);
        $customer = $this->customer();
        $kind = $request->query('kind', 'transactions');
        if ($kind === 'invoices') {
            $rows = DB::table('dashboard_invoices')->where('customer_id', $customer->customer_id)->orderBy('id')->get()
                ->map(fn ($r) => [$r->number, $r->recipient_name, $r->currency, $r->total, $r->status, $r->created_at, $r->due_date]);
            $headers = ['Invoice', 'Recipient', 'Currency', 'Total', 'Status', 'Issued', 'Due'];
        } elseif ($kind === 'payments') {
            $rows = VerifiedPaymentReference::where('user_id', $customer->customer_id)->where('status', 'completed')->orderBy('id')->get()
                ->map(fn ($r) => [$r->payment_id, $r->purchase_type, $r->currency, $r->amount, $r->verified_at]);
            $headers = ['Reference', 'Purchase', 'Currency', 'Amount', 'Paid'];
        } else {
            $rows = $finance->forCustomer($customer)->exportTransactions($request->query('category'), $request->query('period'))
                ->map(fn ($r) => [$r['date'], $r['kind'], $r['label'], $r['currency'] ?? '', $r['amount'], $r['source']]);
            $headers = ['Date', 'Type', 'Description', 'Currency', 'Amount', 'Source'];
        }

        return response()->streamDownload(function () use ($rows, $headers) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $headers);
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($v) => preg_match('/^[\s]*[=+@-]/u', (string) $v) ? "'".$v : $v, $row));
            }
            fclose($out);
        }, $kind.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }
}
