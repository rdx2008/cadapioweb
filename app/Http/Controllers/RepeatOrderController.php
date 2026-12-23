<?php

namespace App\Http\Controllers;

use App\Services\CheckoutPayment;
use App\Services\CheckoutQuote;
use App\Services\TenantState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RepeatOrderController extends Controller
{
    private function data(string $id): array
    {
        $order = DB::table('orders')->where('public_id', $id)->where('source', 'menu')->where('status', 'completed')->firstOrFail();
        abort_unless(app(TenantState::class)->active($order->tenant_id), 404);
        $store = DB::table('stores')->where('tenant_id', $order->tenant_id)->where('id', $order->store_id)->firstOrFail();
        $items = DB::table('order_items')->where('order_id', $order->id)->orderBy('id')->limit(51)->get();
        $entries = [];
        $reason = null;
        $currentItems = [];
        $subtotal = null;
        foreach ($items as $item) {
            $snapshot = json_decode($item->reorder_entry ?? 'null', true);
            if (! is_array($snapshot) || ($snapshot['version'] ?? null) !== 1 || ! is_array($snapshot['entry'] ?? null)) {
                $reason = 'Este pedido não tem todas as escolhas necessárias para repetição automática. Monte uma nova sacola pelo cardápio.';
                break;
            }
            $entries[] = $snapshot['entry'];
        }
        if ($reason === null) {
            $validator = Validator::make(['entries' => $entries], ['entries' => 'required|array|min:1|max:50', 'entries.*' => 'required|array:product_id,quantity,variant_id,choices,flavors,combo_choices',
                'entries.*.product_id' => 'required|integer|min:1', 'entries.*.quantity' => 'required|integer|min:1|max:50', 'entries.*.variant_id' => 'nullable|integer|min:1',
                'entries.*.choices' => 'present|array|max:20', 'entries.*.choices.*' => 'array|max:99', 'entries.*.choices.*.*' => 'integer|min:1',
                'entries.*.flavors' => 'present|array|max:4', 'entries.*.flavors.*' => 'integer|min:1', 'entries.*.combo_choices' => 'present|array|max:10', 'entries.*.combo_choices.*' => 'array|max:10', 'entries.*.combo_choices.*.*' => 'integer|min:1']);
            if ($validator->fails()) {
                $reason = 'As escolhas deste pedido precisam ser refeitas no cardápio atual.';
            }
        }
        if ($reason === null) {
            try {
                $preview = clone $store;
                /** Validate the basket independently of the new fulfillment choice, which is checked again at checkout. */
                $preview->open = true;
                $preview->weekly_hours = null;
                $preview->special_hours = null;
                $preview->minimum_order_cents = 0;
                $method = array_key_first(app(CheckoutPayment::class)->methods($preview));
                $quote = app(CheckoutQuote::class)->calculate($preview, ['cart_lines' => $entries, 'mode' => 'pickup', 'payment_method' => $method]);
                $currentItems = $quote['items'];
                $subtotal = $quote['subtotal_cents'];
            } catch (ValidationException $exception) {
                $reason = 'Não foi possível recuperar todas as escolhas: '.collect($exception->errors())->flatten()->first();
            }
        }

        return compact('order', 'store', 'items', 'entries', 'reason', 'currentItems', 'subtotal');
    }

    public function preview(string $id): Response
    {
        return response()->view('repeat-order', $this->data($id))->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function prepare(Request $request, string $id): RedirectResponse
    {
        $request->validate(['confirmed' => 'accepted']);
        $data = $this->data($id);
        if ($data['reason'] !== null) {
            return redirect()->route('orders.repeat', $id)->withErrors(['repeat' => $data['reason']])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
        }
        $request->session()->flashInput(['cart_lines' => $data['entries'], 'idempotency_key' => (string) Str::uuid(), 'mode' => 'pickup']);

        return redirect('/cardapio/'.$data['store']->slug.'#checkout')->with('success', 'Sua nova sacola está pronta para conferir. Informe seus dados, entrega e pagamento novamente.')->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
