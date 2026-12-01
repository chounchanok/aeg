<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\PushNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderAdminController extends Controller
{
    public const STATUS_LABELS = [
        'pending_payment' => 'รอชำระเงิน',
        'paid' => 'ชำระเงินแล้ว',
        'processing' => 'กำลังดำเนินการ',
        'completed' => 'เสร็จสิ้น',
        'cancelled' => 'ยกเลิก',
    ];

    // 🌟 ตัวกรองชุดเดียวกันทั้งหน้ารายการและ Export (ช่วงวันที่สั่งซื้อ / สถานะ)
    private function filteredQuery(Request $request)
    {
        $query = DB::table('orders')
            ->join('users', 'orders.user_id', '=', 'users.id')
            ->leftJoin('customer_profiles', 'users.id', '=', 'customer_profiles.user_id')
            ->select('orders.*', 'users.username', 'users.email', 'users.phone', 'customer_profiles.first_name', 'customer_profiles.last_name',
                'customer_profiles.company', 'customer_profiles.tax_id', 'customer_profiles.branch');

        if ($request->filled('status') && array_key_exists($request->status, self::STATUS_LABELS)) {
            $query->where('orders.status', $request->status);
        }
        if ($request->filled('from')) {
            $query->whereDate('orders.created_at', '>=', $request->from);
        }
        if ($request->filled('to')) {
            $query->whereDate('orders.created_at', '<=', $request->to);
        }
        return $query;
    }

    public function index(Request $request)
    {
        // ดึงรายการคำสั่งซื้อ พร้อมชื่อลูกค้า
        $orders = $this->filteredQuery($request)
            ->orderBy('orders.created_at', 'desc')
            ->get();

        return view('admin.orders.index', [
            'orders' => $orders,
            'first_level_active_index' => 'orders',
            'second_level_active_index' => '',
            'third_level_active_index' => ''
        ]);
    }

    // 🌟 Export ประวัติคำสั่งซื้อเป็น Excel — ชีต 1 สรุปรายออเดอร์ / ชีต 2 รายการสินค้าในแต่ละออเดอร์
    public function export(Request $request)
    {
        $orders = $this->filteredQuery($request)->orderBy('orders.created_at', 'desc')->get();
        $items = DB::table('order_items')->whereIn('order_id', $orders->pluck('id')->all() ?: [0])->orderBy('id')->get()->groupBy('order_id');
        $addresses = DB::table('customer_addresses')->whereIn('id', $orders->pluck('address_id')->filter()->unique()->all() ?: [0])->get()->keyBy('id');

        $fmtAddr = function ($a) {
            if (!$a) return '';
            return trim(implode(' ', array_filter([
                $a->contact_name ?? null, $a->contact_phone ?? null, $a->address_line ?? null,
                !empty($a->subdistrict) ? 'ต.' . $a->subdistrict : null, !empty($a->district) ? 'อ.' . $a->district : null,
                !empty($a->province) ? 'จ.' . $a->province : null, $a->zipcode ?? null,
            ])));
        };

        $orderRows = [];
        $itemRows = [];
        foreach ($orders as $o) {
            $name = trim(($o->first_name ?? '') . ' ' . ($o->last_name ?? '')) ?: ($o->username ?? '');
            $its = $items->get($o->id, collect());
            $orderRows[] = [
                $o->order_number,
                \App\Support\XlsxExport::dt($o->created_at),
                self::STATUS_LABELS[$o->status] ?? $o->status,
                'CUS-' . str_pad($o->user_id, 5, '0', STR_PAD_LEFT),
                $name,
                $o->company ?? '',
                $o->tax_id ?? '',
                $o->branch ?? '',
                $o->phone ?? '',
                $o->email ?? '',
                $its->map(fn ($i) => $i->product_name . ' x' . $i->quantity)->implode(', '),
                (float) $o->subtotal,
                (float) $o->discount,
                (float) $o->total_amount,
                $o->coupon_code ?? '',
                $o->payment_gateway ? strtoupper($o->payment_gateway) : '',
                $o->gateway_transaction_id ?? '',
                \App\Support\XlsxExport::dt($o->preferred_date ?? null, 'd/m/Y'),
                $fmtAddr($o->address_id ? $addresses->get($o->address_id) : null),
                $o->note ?? '',
            ];
            foreach ($its as $i) {
                $itemRows[] = [
                    $o->order_number,
                    \App\Support\XlsxExport::dt($o->created_at),
                    self::STATUS_LABELS[$o->status] ?? $o->status,
                    $name,
                    $i->product_name,
                    isset($i->duration_months) && $i->duration_months ? (int) $i->duration_months : '',
                    (int) $i->quantity,
                    (float) $i->price,
                    (float) $i->price * (int) $i->quantity,
                ];
            }
        }

        return \App\Support\XlsxExport::download('orders-' . now()->format('Ymd-His') . '.xlsx', [
            'คำสั่งซื้อ' => [
                'headers' => ['เลขที่ออเดอร์', 'วันที่สั่งซื้อ', 'สถานะ', 'รหัสลูกค้า', 'ชื่อลูกค้า', 'บริษัท', 'เลขผู้เสียภาษี', 'สาขา', 'เบอร์โทร', 'อีเมล',
                    'รายการสินค้า', 'ยอดก่อนส่วนลด', 'ส่วนลด', 'ยอดสุทธิ', 'โค้ดส่วนลด', 'ช่องทางชำระ', 'เลขอ้างอิงการชำระ', 'วันที่นัดเข้าบริการ', 'ที่อยู่', 'หมายเหตุ'],
                'rows' => $orderRows,
            ],
            'รายการสินค้า' => [
                'headers' => ['เลขที่ออเดอร์', 'วันที่สั่งซื้อ', 'สถานะ', 'ชื่อลูกค้า', 'สินค้า/บริการ', 'ระยะเวลา (เดือน)', 'จำนวน', 'ราคาต่อหน่วย', 'รวม'],
                'rows' => $itemRows,
            ],
        ]);
    }

    public function show($id)
    {
        // 1. ดึงข้อมูลออเดอร์และลูกค้า
        $order = DB::table('orders')
            ->join('users', 'orders.user_id', '=', 'users.id')
            ->leftJoin('customer_profiles', 'users.id', '=', 'customer_profiles.user_id')
            ->select('orders.*', 'users.username', 'users.email', 'users.phone', 'customer_profiles.first_name', 'customer_profiles.last_name')
            ->where('orders.id', $id)
            ->first();

        if (!$order) abort(404);

        // 2. ดึงรายการสินค้าในออเดอร์นี้ (Order Items)
        $orderItems = DB::table('order_items')->where('order_id', $id)->get();

        // 3. ดึงข้อมูลที่อยู่จัดส่ง (ถ้ามี)
        $address = null;
        if ($order->address_id) {
            $address = DB::table('customer_addresses')->where('id', $order->address_id)->first();
        }

        return view('admin.orders.show', [
            'order' => $order,
            'orderItems' => $orderItems,
            'address' => $address,
            'first_level_active_index' => 'orders',
            'second_level_active_index' => '',
            'third_level_active_index' => ''
        ]);
    }

    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:pending_payment,paid,processing,completed,cancelled'
        ]);

        $statusLabels = [
            'pending_payment' => 'รอชำระเงิน',
            'paid' => 'ชำระเงินเรียบร้อยแล้ว',
            'processing' => 'กำลังดำเนินการจัดส่ง',
            'completed' => 'จัดส่งสำเร็จ',
            'cancelled' => 'ยกเลิกคำสั่งซื้อ',
        ];

        // 🌟 ดึง user_id (เจ้าของออเดอร์) ไว้ก่อน เพื่อใช้แจ้งเตือนหลังอัปเดตสถานะสำเร็จ
        $order = DB::table('orders')->where('id', $id)->first();

        if (!$order) {
            return redirect()->back()->with('error', 'ไม่พบคำสั่งซื้อนี้ในระบบ');
        }

        DB::beginTransaction();
        try {
            DB::table('orders')->where('id', $id)->update([
                'status' => $request->status,
                'updated_at' => now()
            ]);

            // 🌟 บันทึกการแจ้งเตือนในระบบ (แสดงในกระดิ่งแจ้งเตือนหน้าเว็บ) ให้ลูกค้าเจ้าของออเดอร์นี้
            $notifyTitle = 'สถานะคำสั่งซื้อมีการอัปเดต';
            $notifyBody = 'คำสั่งซื้อ #' . $order->order_number . ' ของคุณเปลี่ยนสถานะเป็น: '
                . ($statusLabels[$request->status] ?? $request->status);

            DB::table('notifications')->insert([
                'user_id' => $order->user_id,
                'title' => $notifyTitle,
                'body' => $notifyBody,
                'type' => 'order',
                'target_type' => 'order', // 🌟 กดแล้วเปิดหน้ารายละเอียดออเดอร์ในแอป
                'target_id' => $id,
                'is_read' => false,
                'created_at' => now(),
                'updated_at' => now()
            ]);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->with('error', 'เกิดข้อผิดพลาด: ' . $e->getMessage());
        }

        // 🌟 ยิง Push Notification (FCM) ไปยังมือถือของลูกค้า — ทำหลัง commit เสร็จแล้ว และห้ามทำให้ request ล้มเหลว
        // แม้ว่าการส่ง push จะผิดพลาด (เช่น ยังไม่ได้ตั้งค่า Firebase credentials) เพราะสถานะออเดอร์อัปเดตสำเร็จไปแล้ว
        try {
            PushNotificationService::sendToUser($order->user_id, $notifyTitle, $notifyBody, [
                'type' => 'order_status',
                'order_id' => (string) $id,
                'order_number' => $order->order_number,
                'status' => $request->status,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[OrderAdminController] ส่ง push แจ้งเตือนล้มเหลว: ' . $e->getMessage());
        }

        // 🌟 ออเดอร์ชำระแล้ว → ยอดซื้อเพิ่ม เช็คเลื่อนระดับสมาชิก
        \App\Services\LoyaltyTierService::evaluateQuietly((int) $order->user_id);

        return redirect()->back()->with('success', 'อัปเดตสถานะคำสั่งซื้อเรียบร้อยแล้ว');
    }

    // ==========================================
    // 🌟 อัปโหลดใบเสนอราคา / ใบเสร็จรับเงิน ให้คำสั่งซื้อนี้ (แอดมินสร้าง/แนบไฟล์จากหลังบ้าน)
    // ลูกค้าจะเห็นลิงก์และดาวน์โหลดได้จากแอป ผ่าน GET /ecommerce/orders/{id} และ GET /ecommerce/orders
    // ==========================================
    public function uploadDocuments(Request $request, $id)
    {
        $request->validate([
            'quotation' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:20480', // สูงสุด 20MB
            'receipt' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:20480',
        ]);

        if (!$request->hasFile('quotation') && !$request->hasFile('receipt')) {
            return redirect()->back()->with('error', 'กรุณาเลือกไฟล์ใบเสนอราคาหรือใบเสร็จอย่างน้อย 1 ไฟล์');
        }

        $order = DB::table('orders')->where('id', $id)->first();
        if (!$order) {
            return redirect()->back()->with('error', 'ไม่พบคำสั่งซื้อนี้ในระบบ');
        }

        $updateData = ['updated_at' => now()];
        $notifyMessages = [];

        if ($request->hasFile('quotation')) {
            $path = $request->file('quotation')->store('order-documents/quotations', 'public');
            $updateData['quotation_url'] = url('storage/' . $path);
            $notifyMessages[] = 'ใบเสนอราคา';
        }

        if ($request->hasFile('receipt')) {
            $path = $request->file('receipt')->store('order-documents/receipts', 'public');
            $updateData['receipt_url'] = url('storage/' . $path);
            $notifyMessages[] = 'ใบเสร็จรับเงิน';
        }

        DB::table('orders')->where('id', $id)->update($updateData);

        // 🌟 แจ้งเตือนลูกค้าเจ้าของออเดอร์ว่ามีเอกสารใหม่ให้ดาวน์โหลด (แสดงในกระดิ่งแจ้งเตือนหน้าเว็บ/แอป)
        $docLabel = implode(' และ', $notifyMessages);
        $notifyTitle = "$docLabel พร้อมให้ดาวน์โหลดแล้ว";
        $notifyBody = "$docLabel สำหรับคำสั่งซื้อ #{$order->order_number} พร้อมให้ดาวน์โหลดแล้ว กดดูรายละเอียดออเดอร์เพื่อดาวน์โหลด";

        DB::table('notifications')->insert([
            'user_id' => $order->user_id,
            'title' => $notifyTitle,
            'body' => $notifyBody,
            'type' => 'order',
            'target_type' => 'order',
            'target_id' => $id,
            'is_read' => false,
            'created_at' => now(),
            'updated_at' => now()
        ]);

        try {
            PushNotificationService::sendToUser($order->user_id, $notifyTitle, $notifyBody, [
                'type' => 'order_document',
                'order_id' => (string) $id,
                'order_number' => $order->order_number,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[OrderAdminController] ส่ง push แจ้งเตือนเอกสารล้มเหลว: ' . $e->getMessage());
        }

        return redirect()->back()->with('success', "อัปโหลด{$docLabel}เรียบร้อยแล้ว");
    }
}