<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use PhpOffice\PhpSpreadsheet\IOFactory;
use App\Services\LoyaltyTierService;
use App\Support\XlsxExport;

class CustomerAdminController extends Controller
{
    // 1. หน้าแสดงรายชื่อลูกค้าทั้งหมด
    public function index()
    {
        $customers = DB::table('users')
            ->leftJoin('customer_profiles', 'users.id', '=', 'customer_profiles.user_id')
            // 🌟 Tier / แต้มสมาชิก (คอมเมนต์ข้อ 4) — Tier อยู่ที่ customer_wallets.current_tier_id
            ->leftJoin('customer_wallets', 'users.id', '=', 'customer_wallets.user_id')
            ->leftJoin('loyalty_tiers', 'customer_wallets.current_tier_id', '=', 'loyalty_tiers.id')
            ->where('users.role', 'customer')
            ->select('users.id', 'users.username', 'users.email', 'users.phone', 'customer_profiles.first_name', 'customer_profiles.last_name', 'customer_profiles.company', 'users.created_at',
                'loyalty_tiers.name as tier_name', 'customer_wallets.current_points', 'customer_wallets.member_id')
            ->orderBy('users.created_at', 'desc')
            ->get();

        return view('admin.customers.index', [
            'customers' => $customers,
            'first_level_active_index' => 'customers',
            'second_level_active_index' => '',
            'third_level_active_index' => ''
        ]);
    }

    // 2. หน้าดูรายละเอียดลูกค้าและสินค้าที่ลูกค้ามี
    public function show($id)
    {
        $customer = DB::table('users')->leftJoin('customer_profiles', 'users.id', '=', 'customer_profiles.user_id')->where('users.id', $id)->select('users.*', 'customer_profiles.first_name', 'customer_profiles.last_name', 'customer_profiles.address', 'customer_profiles.profile_image_url', 'customer_profiles.tax_id', 'customer_profiles.branch', 'customer_profiles.is_invoice_customer', 'customer_profiles.invoice_payment_method')->first();
        if (!$customer) abort(404);

        // 🌟 ข้อมูลทั้งหมดที่ลูกค้ากรอกตอนสมัคร/แก้ไขโปรไฟล์ (มือถือ/เว็บ) — ดึงทั้งแถวเพื่อไม่พังถ้าบางคอลัมน์ไม่มี
        $profile = DB::table('customer_profiles')->where('user_id', $id)->first();
        $serviceInteresting = [];
        if ($profile && !empty($profile->service_interesting)) {
            $decoded = json_decode($profile->service_interesting, true);
            $serviceInteresting = is_array($decoded) ? array_values(array_filter($decoded, fn ($v) => is_string($v) && $v !== '')) : [];
        }
        // ที่อยู่ที่ลูกค้าบันทึกไว้ในแอป/เว็บ (ที่อยู่หลักขึ้นก่อน, ไม่รวมที่ลบแล้ว)
        $addressQuery = DB::table('customer_addresses')->where('user_id', $id);
        if (\Illuminate\Support\Facades\Schema::hasColumn('customer_addresses', 'deleted_at')) {
            $addressQuery->whereNull('deleted_at');
        }
        $addresses = $addressQuery->orderByDesc('is_default')->orderByDesc('id')->get();

        $customerProducts = DB::table('customer_products')->where('customer_id', $id)->orderBy('created_at', 'desc')->get();
        $masterProducts = DB::table('products')->where('is_active', true)->get();

        // 🌟 ดึงข้อมูล Master ของประกันและตู้เซฟ
        $masterInsurances = DB::table('insurances')->get();
        $masterLockers = DB::table('smart_lockers')->get();

        // 🌟 ระดับสมาชิก: ประเมินใหม่ทุกครั้งที่เปิดหน้า (เช็คครบ 1 ปี / ถึงเกณฑ์) แล้วค่อยดึงข้อมูล
        LoyaltyTierService::evaluateQuietly((int) $id);
        $tierStatus = DB::table('customer_wallets')->where('user_id', $id)->exists() ? LoyaltyTierService::status((int) $id) : null;
        $tierHistory = DB::table('customer_tier_histories as h')
            ->leftJoin('loyalty_tiers as f', 'h.from_tier_id', '=', 'f.id')
            ->leftJoin('loyalty_tiers as t', 'h.to_tier_id', '=', 't.id')
            ->leftJoin('users as a', 'h.changed_by', '=', 'a.id')
            ->where('h.user_id', $id)
            ->orderByDesc('h.created_at')->orderByDesc('h.id')
            ->limit(30)
            ->get(['h.*', 'f.name as from_name', 't.name as to_name', 'a.username as admin_name']);

        // 🌟 ข้อมูลแต้มสะสม (wallet + tier)
        $wallet = DB::table('customer_wallets')
            ->leftJoin('loyalty_tiers', 'customer_wallets.current_tier_id', '=', 'loyalty_tiers.id')
            ->where('customer_wallets.user_id', $id)
            ->select('customer_wallets.current_points', 'customer_wallets.member_id', 'loyalty_tiers.name as tier_name')
            ->first();

        // 🌟 ประวัติการได้รับ/ใช้แต้ม (ล่าสุด 100 รายการ)
        $pointHistory = DB::table('point_transactions')
            ->where('user_id', $id)
            ->orderBy('created_at', 'desc')
            ->limit(100)
            ->get();

        // 🌟 ของรางวัล/คูปองที่ลูกค้าแลกไปแล้วทั้งหมด (ทั้งที่ใช้แล้วและยังไม่ได้ใช้)
        $redeemedRewards = DB::table('customer_reward_codes')
            ->join('rewards', 'customer_reward_codes.reward_id', '=', 'rewards.id')
            ->where('customer_reward_codes.user_id', $id)
            ->select(
                'customer_reward_codes.id',
                'customer_reward_codes.code',
                'customer_reward_codes.status',
                'customer_reward_codes.discount_amount',
                'customer_reward_codes.used_at',
                'customer_reward_codes.created_at as redeemed_at',
                'rewards.title_th as reward_title',
                'rewards.image_url',
                'rewards.reward_type'
            )
            ->orderBy('customer_reward_codes.created_at', 'desc')
            ->get();

        return view('admin.customers.show', [
            'customer' => $customer,
            'profile' => $profile,
            'serviceInteresting' => $serviceInteresting,
            'addresses' => $addresses,
            'customerProducts' => $customerProducts,
            'masterProducts' => $masterProducts,
            'masterInsurances' => $masterInsurances, // 🌟 ส่งตัวแปรเพิ่ม
            'masterLockers' => $masterLockers,       // 🌟 ส่งตัวแปรเพิ่ม
            'wallet' => $wallet,
            'tierStatus' => $tierStatus,
            'tierHistory' => $tierHistory,
            'pointHistory' => $pointHistory,
            'redeemedRewards' => $redeemedRewards,
            'first_level_active_index' => 'customers',
            'second_level_active_index' => '',
            'third_level_active_index' => ''
        ]);
    }

    // 🌟 กดใช้คูปองแทนลูกค้า (เช่น ลูกค้าโทรมาแจ้งว่าจะใช้คูปองหน้าร้าน แอดมินกดปิดโค้ดให้)
    public function markRewardCodeUsed($id, $codeId)
    {
        $code = DB::table('customer_reward_codes')->where('id', $codeId)->where('user_id', $id)->first();
        if (!$code) abort(404);

        if ($code->status !== 'active') {
            return redirect()->back()->with('error', 'คูปองนี้ถูกใช้งานไปแล้ว หรือไม่สามารถใช้ได้อีก');
        }

        DB::table('customer_reward_codes')->where('id', $codeId)->update([
            'status' => 'used',
            'used_at' => now(),
            'updated_at' => now()
        ]);

        return redirect()->back()->with('success', 'ใช้คูปองแทนลูกค้าเรียบร้อยแล้ว');
    }

    // 🌟 ตั้งค่าลูกค้า "วางบิลรายเดือน" (ดู resources/views/admin/customers/show.blade.php) — ควบคุมว่าคำสั่งซื้อ
    // ที่ยังไม่ชำระของลูกค้าคนนี้จะถูกรวบเป็นใบแจ้งหนี้เดียวตอนสิ้นเดือนหรือไม่ (ดู InvoiceGenerationService)
    public function updateInvoiceSettings(Request $request, $id)
    {
        $request->validate([
            'is_invoice_customer' => 'required|boolean',
            'invoice_payment_method' => 'required|in:gateway,bank_transfer',
        ]);

        DB::table('customer_profiles')->updateOrInsert(
            ['user_id' => $id],
            [
                'is_invoice_customer' => $request->boolean('is_invoice_customer'),
                'invoice_payment_method' => $request->invoice_payment_method,
                'updated_at' => now(),
            ]
        );

        return redirect()->back()->with('success', 'บันทึกการตั้งค่าใบแจ้งหนี้รายเดือนเรียบร้อยแล้ว');
    }

    // ==========================================
    // ส่วนนำเข้าแต้มลูกค้าเป็นชุดผ่านไฟล์ Excel
    // คอลัมน์ที่ 1 = เบอร์โทรลูกค้า, คอลัมน์ที่ 2 = จำนวนแต้มที่จะบวกเพิ่ม (แถวแรกเป็นหัวตาราง จะถูกข้ามอัตโนมัติ)
    // ==========================================

    // 4. หน้าอัปโหลดไฟล์ + ประวัติการนำเข้าที่ผ่านมา
    public function pointsImportForm()
    {
        $batches = DB::table('point_import_batches')
            ->orderBy('created_at', 'desc')
            ->limit(50)
            ->get();

        return view('admin.customers.points-import', [
            'batches' => $batches,
            'first_level_active_index' => 'customers',
            'second_level_active_index' => '',
            'third_level_active_index' => ''
        ]);
    }

    // 5. รับไฟล์ Excel มาประมวลผลนำเข้าแต้ม
    public function pointsImportStore(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv|max:5120',
        ]);

        $file = $request->file('file');
        $originalName = $file->getClientOriginalName();

        try {
            $spreadsheet = IOFactory::load($file->getRealPath());
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', 'ไม่สามารถอ่านไฟล์นี้ได้ กรุณาตรวจสอบว่าเป็นไฟล์ Excel (.xlsx/.xls) หรือ .csv ที่ถูกต้อง');
        }

        // อ่านทั้งชีตเป็น array (index เริ่มที่ 0), ตัดแถวหัวตาราง (แถวแรก) ทิ้ง
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);
        $header = array_shift($rows) ?? [];

        // 🌟 หาตำแหน่งคอลัมน์จากหัวตาราง (เบอร์โทร / อีเมล / แต้ม) — รองรับทั้งไฟล์ใหม่ 3 คอลัมน์ และไฟล์เดิม 2 คอลัมน์
        [$phoneCol, $emailCol, $pointsCol] = $this->detectPointImportColumns($header);

        // หา tier ที่ min_spending ต่ำสุดไว้ล่วงหน้า เผื่อต้องสร้าง wallet ใหม่ให้ลูกค้าที่ยังไม่เคยมี
        $defaultTierId = DB::table('loyalty_tiers')->orderBy('min_spending', 'asc')->value('id');

        $batchId = DB::table('point_import_batches')->insertGetId([
            'admin_id' => Auth::id(),
            'original_filename' => $originalName,
            'total_rows' => count($rows),
            'success_count' => 0,
            'fail_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $successCount = 0;
        $failDetails = [];

        foreach ($rows as $index => $row) {
            $lineNo = $index + 2; // +1 เพราะ index เริ่มที่ 0, +1 อีกทีเพราะตัดแถวหัวตารางออกไปแล้ว
            $rawPhone = $phoneCol !== null ? trim((string) ($row[$phoneCol] ?? '')) : '';
            $rawEmail = $emailCol !== null ? trim((string) ($row[$emailCol] ?? '')) : '';
            $rawPoints = $pointsCol !== null ? trim((string) ($row[$pointsCol] ?? '')) : '';

            if ($rawPhone === '' && $rawEmail === '' && $rawPoints === '') {
                continue; // ข้ามแถวว่างเปล่า
            }

            $fail = fn ($reason) => ['row' => $lineNo, 'phone' => $rawPhone, 'email' => $rawEmail, 'reason' => $reason];
            $points = (int) preg_replace('/[^0-9\-]/', '', $rawPoints);

            if ($rawPhone === '' && $rawEmail === '') {
                $failDetails[] = $fail('ไม่มีทั้งเบอร์โทรและอีเมล');
                continue;
            }
            if ($points === 0) {
                $failDetails[] = $fail('จำนวนแต้มไม่ถูกต้องหรือเป็น 0');
                continue;
            }

            // 🌟 หาลูกค้า: เบอร์โทรเป็นหลัก → ถ้าไม่มีเบอร์ / เบอร์ผิดรูปแบบ / ไม่พบเบอร์ในระบบ จึงใช้อีเมลแทน
            [$user, $matchedBy, $reason] = $this->findCustomerForPointImport($rawPhone, $rawEmail);
            if (!$user) {
                $failDetails[] = $fail($reason);
                continue;
            }

            DB::beginTransaction();
            try {
                $wallet = DB::table('customer_wallets')->where('user_id', $user->id)->first();
                if ($wallet) {
                    DB::table('customer_wallets')->where('user_id', $user->id)->increment('current_points', $points);
                } else {
                    DB::table('customer_wallets')->insert([
                        'user_id' => $user->id,
                        'current_tier_id' => $defaultTierId,
                        'current_points' => $points,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                DB::table('point_transactions')->insert([
                    'import_batch_id' => $batchId,
                    'user_id' => $user->id,
                    'amount' => $points,
                    'type' => 'adjust', // ยืมค่า enum เดิม (earn/redeem/adjust) ที่มีอยู่แล้ว ไม่ต้องแก้โครงสร้างตาราง
                    'reference_id' => 'IMPORT-' . $batchId,
                    'description' => 'นำเข้าแต้มโดยแอดมิน (ไฟล์: ' . $originalName . ', แถวที่ ' . $lineNo . ', จับคู่ด้วย' . ($matchedBy === 'email' ? 'อีเมล' : 'เบอร์โทร') . ')',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::commit();
                $successCount++;
                LoyaltyTierService::evaluateQuietly((int) $user->id); // 🌟 ได้แต้มแล้วเช็คเลื่อนระดับทันที
            } catch (\Throwable $e) {
                DB::rollBack();
                $failDetails[] = $fail('บันทึกไม่สำเร็จ: ' . $e->getMessage());
            }
        }

        DB::table('point_import_batches')->where('id', $batchId)->update([
            'success_count' => $successCount,
            'fail_count' => count($failDetails),
            'fail_details' => json_encode($failDetails, JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);

        return redirect()->route('admin.customers.points-import.show', $batchId)
            ->with('success', "นำเข้าแต้มเสร็จสิ้น สำเร็จ {$successCount} รายการ ไม่สำเร็จ " . count($failDetails) . ' รายการ');
    }

    // 🌟 เพิ่ม/หักแต้มรายคนจากหน้ารายละเอียดลูกค้า (ไม่ต้องผ่านไฟล์ CSV)
    public function adjustPoints(Request $request, $id)
    {
        $data = $request->validate([
            'direction' => 'required|in:add,deduct',
            'points' => 'required|integer|min:1|max:10000000',
            'note' => 'required|string|max:200',
        ], [
            'points.required' => 'กรุณากรอกจำนวนแต้ม',
            'points.min' => 'จำนวนแต้มต้องมากกว่า 0',
            'note.required' => 'กรุณาระบุเหตุผล (จะแสดงในประวัติแต้มของลูกค้า)',
        ]);

        $customer = DB::table('users')->where('id', $id)->where('role', 'customer')->first();
        abort_unless($customer, 404);

        $amount = $data['direction'] === 'add' ? (int) $data['points'] : -(int) $data['points'];
        $admin = Auth::user();
        $result = LoyaltyTierService::adjustPoints(
            (int) $id,
            $amount,
            trim($data['note']) . ' (โดยแอดมิน ' . ($admin->username ?? $admin->name ?? $admin->id) . ')',
            (int) Auth::id(),
            'ADMIN-' . Auth::id()
        );

        return back()->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    // 🌟 กดประเมินระดับสมาชิกใหม่ทันที (เช่น หลังแก้เกณฑ์ หรือหลังลูกค้าชำระเงินนอกระบบ)
    public function evaluateTier($id)
    {
        abort_unless(DB::table('users')->where('id', $id)->exists(), 404);
        $before = DB::table('customer_wallets')->where('user_id', $id)->value('current_tier_id');
        $status = LoyaltyTierService::evaluate((int) $id, (int) Auth::id());
        $changed = (int) $before !== (int) $status['tier_id'];

        return back()->with('success', $changed
            ? 'ประเมินแล้ว — ระดับสมาชิกเปลี่ยนเป็น ' . $status['tier_name']
            : 'ประเมินแล้ว — ระดับสมาชิกยังเป็น ' . $status['tier_name'] . ' (ใช้ได้ถึง ' . ($status['tier_expires_at'] ? \Carbon\Carbon::parse($status['tier_expires_at'])->format('d/m/Y') : '-') . ')');
    }

    // 🌟 ตั้งค่าเกณฑ์ระดับสมาชิก (แต้มสะสม / ยอดซื้อ ในรอบ 12 เดือน)
    public function tierSettings()
    {
        return view('admin.customers.tier-settings', [
            'tiers' => LoyaltyTierService::tiers(),
            'first_level_active_index' => 'customers',
            'second_level_active_index' => '',
            'third_level_active_index' => ''
        ]);
    }

    public function tierSettingsUpdate(Request $request)
    {
        $data = $request->validate([
            'tiers' => 'required|array',
            'tiers.*.min_points' => 'nullable|integer|min:0',
            'tiers.*.min_spending' => 'nullable|numeric|min:0',
        ]);

        foreach ($data['tiers'] as $tierId => $row) {
            DB::table('loyalty_tiers')->where('id', (int) $tierId)->update([
                'min_points' => ($row['min_points'] ?? '') === '' ? null : (int) $row['min_points'],
                'min_spending' => ($row['min_spending'] ?? '') === '' ? null : (float) $row['min_spending'],
                'updated_at' => now(),
            ]);
        }

        return back()->with('success', 'บันทึกเกณฑ์ระดับสมาชิกแล้ว — ลูกค้าจะถูกประเมินใหม่เมื่อได้แต้ม/ชำระเงิน/เปิดดูโปรไฟล์ หรือรัน php artisan loyalty:refresh-tiers --all');
    }

    // 6. หน้ารายละเอียดผลลัพธ์การนำเข้าแต่ละครั้ง (ดูว่าแถวไหนพลาดเพราะอะไร)
    public function pointsImportShow($batchId)
    {
        $batch = DB::table('point_import_batches')->where('id', $batchId)->first();
        if (!$batch) abort(404);

        $failDetails = $batch->fail_details ? json_decode($batch->fail_details, true) : [];

        $successRows = DB::table('point_transactions')
            ->join('users', 'point_transactions.user_id', '=', 'users.id')
            ->leftJoin('customer_profiles', 'users.id', '=', 'customer_profiles.user_id')
            ->where('point_transactions.import_batch_id', $batchId)
            ->select(
                'users.id as user_id',
                'users.phone',
                'users.email',
                'point_transactions.description',
                'customer_profiles.first_name',
                'customer_profiles.last_name',
                'point_transactions.amount',
                'point_transactions.created_at'
            )
            ->orderBy('point_transactions.id', 'asc')
            ->get();

        return view('admin.customers.points-import-show', [
            'batch' => $batch,
            'failDetails' => $failDetails,
            'successRows' => $successRows,
            'first_level_active_index' => 'customers',
            'second_level_active_index' => '',
            'third_level_active_index' => ''
        ]);
    }

    /**
     * 🌟 หาตำแหน่งคอลัมน์ [เบอร์โทร, อีเมล, แต้ม] จากหัวตาราง
     * - หัวตารางมีคำว่า เบอร์/โทร/phone/tel/mobile, อีเมล/email/mail, แต้ม/คะแนน/พอยท์/point → ใช้ตามนั้น (สลับลำดับได้)
     * - อ่านหัวตารางไม่ออก: มีตั้งแต่ 3 คอลัมน์ = เบอร์โทร | อีเมล | แต้ม, มี 2 คอลัมน์ = เบอร์โทร | แต้ม (ไฟล์รูปแบบเดิม)
     */
    private function detectPointImportColumns(array $header): array
    {
        $phone = $email = $points = null;
        foreach ($header as $i => $cell) {
            $h = mb_strtolower(trim((string) $cell));
            if ($h === '') continue;
            if ($email === null && preg_match('/อีเมล|อีเมว|e-?mail|mail/u', $h)) { $email = $i; continue; }
            if ($phone === null && preg_match('/เบอร์|โทร|phone|tel|mobile/u', $h)) { $phone = $i; continue; }
            if ($points === null && preg_match('/แต้ม|คะแนน|พอยท์|พอยต์|point/u', $h)) { $points = $i; continue; }
        }

        if ($points !== null && ($phone !== null || $email !== null)) {
            return [$phone, $email, $points];
        }

        $filled = count(array_filter($header, fn ($c) => trim((string) $c) !== ''));
        return $filled >= 3 ? [0, 1, 2] : [0, null, 1];
    }

    /**
     * 🌟 หาลูกค้าสำหรับนำเข้าแต้ม — เบอร์โทรเป็นหลัก ถ้าใช้เบอร์ไม่ได้ค่อยใช้อีเมล
     * @return array [user|null, 'phone'|'email'|null, เหตุผลเมื่อไม่พบ]
     */
    private function findCustomerForPointImport(string $rawPhone, string $rawEmail): array
    {
        $phoneReason = null;
        if ($rawPhone !== '') {
            $phone = $this->normalizePhone($rawPhone);
            if (!preg_match('/^0[0-9]{8,9}$/', $phone)) {
                $phoneReason = 'รูปแบบเบอร์โทรไม่ถูกต้อง';
            } else {
                $user = DB::table('users')->where('phone', $phone)->where('role', 'customer')->first();
                if ($user) {
                    return [$user, 'phone', null];
                }
                $phoneReason = 'ไม่พบลูกค้าเบอร์นี้ในระบบ';
            }
        }

        if ($rawEmail !== '') {
            $email = mb_strtolower($rawEmail);
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return [null, null, trim(($phoneReason ? $phoneReason . ' และ' : '') . 'รูปแบบอีเมลไม่ถูกต้อง')];
            }
            $users = DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->where('role', 'customer')->limit(2)->get();
            if ($users->count() === 1) {
                return [$users->first(), 'email', null];
            }
            if ($users->count() > 1) {
                return [null, null, 'อีเมลนี้ซ้ำกันหลายบัญชี กรุณาระบุเบอร์โทร'];
            }
            return [null, null, ($phoneReason ? $phoneReason . ' และ' : '') . 'ไม่พบลูกค้าอีเมลนี้ในระบบ'];
        }

        return [null, null, $phoneReason ?? 'ไม่พบลูกค้าในระบบ'];
    }

    // ปรับรูปแบบเบอร์โทรให้เป็นมาตรฐานเดียวกับที่ระบบเก็บไว้ (เลขไทยขึ้นต้นด้วย 0 ไม่มีรหัสประเทศ)
    // ใช้ตรรกะเดียวกับ AuthController::login() เพื่อให้ match กับ users.phone ได้ถูกต้อง
    private function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/[^0-9+]/', '', $phone);

        if (str_starts_with($phone, '+66')) {
            $phone = '0' . substr($phone, 3);
        } elseif (str_starts_with($phone, '66') && strlen($phone) == 11) {
            $phone = '0' . substr($phone, 2);
        }

        if (strlen($phone) == 9 && in_array(substr($phone, 0, 1), ['6', '8', '9'])) {
            $phone = '0' . $phone;
        }

        return $phone;
    }

    // 3. ฟังก์ชันบันทึกการเพิ่มสินค้าให้ลูกค้า
    public function storeProduct(Request $request, $id)
    {
        $request->validate([
            'master_product_id' => 'required',
            'serial_number' => 'nullable|string|unique:customer_products,serial_number',
            'purchase_date' => 'nullable|date',
            'warranty_expire_date' => 'nullable|date',
        ]);

        // ดึงชื่อสินค้าจาก Master มาบันทึก (ตามที่ออกแบบ DB ไว้ว่าเก็บแค่ชื่อ)
        $masterProduct = DB::table('products')->where('id', $request->master_product_id)->first();

        // 🌟 ค่าตั้งต้นจากบริการ: วันหมดสัญญา (ถ้าไม่ได้กรอก) และโควต้าเข้าบริการ
        $purchaseDate = $request->purchase_date ?: now()->toDateString();
        $warrantyExpire = $request->warranty_expire_date
            ?: (!empty($masterProduct->contract_months) ? \Carbon\Carbon::parse($purchaseDate)->addMonthsNoOverflow((int) $masterProduct->contract_months)->toDateString() : null);

        $customerProductId = DB::table('customer_products')->insertGetId([
            'customer_id' => $id,
            'reference_type' => 'product', // 🌟 เพิ่มบรรทัดนี้
            'reference_id' => $request->master_product_id, // 🌟 เพิ่มบรรทัดนี้
            'product_name' => $masterProduct->name_th . ' / ' . $masterProduct->name_en,
            'serial_number' => $request->serial_number,
            'purchase_date' => $purchaseDate,
            'warranty_expire_date' => $warrantyExpire,
            'total_service_count' => (int) ($masterProduct->service_visits ?? 0),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now()
        ]);

        // 🌟 สร้างแผนบำรุงรักษาจากค่าตั้งต้นของบริการ (ถ้ามี)
        \App\Services\MaintenancePlanService::applyFromProduct($customerProductId);
        $hasPlan = DB::table('customer_products')->where('id', $customerProductId)->whereNotNull('visit_interval_months')->exists();

        return redirect()->back()->with('success', 'เพิ่มสินค้าให้ลูกค้าเรียบร้อยแล้ว'
            . ($hasPlan ? ' — สร้างแผนบำรุงรักษาให้แล้ว (ปรับวัน/ช่างประจำได้ที่เมนูแผนบำรุงรักษา)' : ''));
    }

    // ฟังก์ชันบันทึกการเพิ่ม ประกันภัย ให้ลูกค้า
    public function storeInsurance(Request $request, $id)
    {
        $request->validate(['master_insurance_id' => 'required', 'purchase_date' => 'required|date']);

        $insurance = DB::table('insurances')->where('id', $request->master_insurance_id)->first();
        $name = $insurance->title ?? $insurance->name_th ?? 'ประกันภัย';

        DB::table('customer_products')->insert([
            'customer_id' => $id,
            'reference_type' => 'insurance', // 🌟 เพิ่มบรรทัดนี้
            'reference_id' => $request->master_insurance_id, // 🌟 เพิ่มบรรทัดนี้
            'product_name' => '[ประกันภัย] ' . $name, // 🌟 ใส่ Prefix
            'serial_number' => $request->policy_number, // ใช้ช่อง serial_number เก็บเลขกรมธรรม์
            'purchase_date' => $request->purchase_date,
            'warranty_expire_date' => $request->warranty_expire_date,
            'status' => 'active',
            'created_at' => now(), 'updated_at' => now()
        ]);

        return redirect()->back()->with('success', 'เพิ่มข้อมูลประกันภัยให้ลูกค้าเรียบร้อยแล้ว');
    }

    // ฟังก์ชันบันทึกการเพิ่ม ตู้เซฟนิรภัย ให้ลูกค้า
    public function storeLocker(Request $request, $id)
    {
        $request->validate(['master_locker_id' => 'required', 'purchase_date' => 'required|date']);

        $locker = DB::table('smart_lockers')->where('id', $request->master_locker_id)->first();
        $name = $locker->name ?? $locker->locker_name ?? 'ตู้เซฟนิรภัย';

        DB::table('customer_products')->insert([
            'customer_id' => $id,
            'reference_type' => 'locker', // 🌟 เพิ่มบรรทัดนี้
            'reference_id' => $request->master_locker_id, // 🌟 เพิ่มบรรทัดนี้
            'product_name' => '[ตู้เซฟเช่า] ' . $name, // 🌟 ใส่ Prefix
            'serial_number' => $request->locker_number, // ใช้ช่อง serial_number เก็บหมายเลขตู้/พิน
            'purchase_date' => $request->purchase_date,
            'warranty_expire_date' => $request->warranty_expire_date,
            'status' => 'active',
            'created_at' => now(), 'updated_at' => now()
        ]);

        return redirect()->back()->with('success', 'เพิ่มข้อมูลตู้เซฟนิรภัยให้ลูกค้าเรียบร้อยแล้ว');
    }

    // ==========================================================
    // 🌟 ประวัติพอยท์ทั้งหมด (ได้รับ / ใช้ / ปรับเพิ่ม-ลดโดยแอดมิน) + Export Excel
    // ==========================================================
    public const POINT_TYPE_LABELS = [
        'earn' => 'ได้รับแต้ม',
        'redeem' => 'ใช้แต้ม',
        'adjust' => 'ปรับแต้มโดยแอดมิน',
    ];

    private function pointsQuery(Request $request, ?int $userId = null)
    {
        $q = DB::table('point_transactions as t')
            ->leftJoin('users as u', 't.user_id', '=', 'u.id')
            ->leftJoin('customer_profiles as cp', 't.user_id', '=', 'cp.user_id')
            ->leftJoin('customer_wallets as w', 't.user_id', '=', 'w.user_id')
            ->select('t.*', 'u.username', 'u.email', 'u.phone', 'cp.first_name', 'cp.last_name', 'cp.company', 'w.member_id');

        if ($userId) {
            $q->where('t.user_id', $userId);
        } elseif ($request->filled('customer_id')) {
            $q->where('t.user_id', (int) $request->customer_id);
        }
        if ($request->filled('type') && array_key_exists($request->type, self::POINT_TYPE_LABELS)) {
            $q->where('t.type', $request->type);
        }
        if ($request->direction === 'in') {
            $q->where('t.amount', '>', 0);
        } elseif ($request->direction === 'out') {
            $q->where('t.amount', '<', 0);
        }
        if ($request->filled('from')) {
            $q->whereDate('t.created_at', '>=', $request->from);
        }
        if ($request->filled('to')) {
            $q->whereDate('t.created_at', '<=', $request->to);
        }
        if ($request->filled('q')) {
            $kw = '%' . trim($request->q) . '%';
            $q->where(function ($w) use ($kw) {
                $w->where('u.username', 'like', $kw)->orWhere('u.phone', 'like', $kw)->orWhere('u.email', 'like', $kw)
                  ->orWhere('cp.first_name', 'like', $kw)->orWhere('cp.last_name', 'like', $kw)->orWhere('cp.company', 'like', $kw)
                  ->orWhere('w.member_id', 'like', $kw)->orWhere('t.description', 'like', $kw)->orWhere('t.reference_id', 'like', $kw);
            });
        }
        return $q;
    }

    public function pointsHistory(Request $request)
    {
        $base = $this->pointsQuery($request);
        $summary = (clone $base)->select(DB::raw(
            'COUNT(*) as cnt, COALESCE(SUM(CASE WHEN t.amount > 0 THEN t.amount ELSE 0 END),0) as total_in, COALESCE(SUM(CASE WHEN t.amount < 0 THEN -t.amount ELSE 0 END),0) as total_out'
        ))->first();

        $transactions = $base->orderByDesc('t.created_at')->orderByDesc('t.id')->paginate(50)->withQueryString();

        return view('admin.customers.points-history', [
            'transactions' => $transactions,
            'summary' => $summary,
            'typeLabels' => self::POINT_TYPE_LABELS,
            'first_level_active_index' => 'customers',
            'second_level_active_index' => '',
            'third_level_active_index' => '',
        ]);
    }

    public function pointsHistoryExport(Request $request)
    {
        return $this->exportPoints($request, null, 'points-history-' . now()->format('Ymd-His') . '.xlsx');
    }

    public function customerPointsExport(Request $request, $id)
    {
        abort_unless(DB::table('users')->where('id', $id)->exists(), 404);
        return $this->exportPoints($request, (int) $id, 'points-CUS-' . str_pad($id, 5, '0', STR_PAD_LEFT) . '-' . now()->format('Ymd') . '.xlsx');
    }

    private function exportPoints(Request $request, ?int $userId, string $filename)
    {
        $rows = [];
        foreach ($this->pointsQuery($request, $userId)->orderByDesc('t.created_at')->orderByDesc('t.id')->cursor() as $t) {
            $rows[] = [
                XlsxExport::dt($t->created_at),
                'CUS-' . str_pad($t->user_id, 5, '0', STR_PAD_LEFT),
                $t->member_id ?? '',
                trim(($t->first_name ?? '') . ' ' . ($t->last_name ?? '')) ?: ($t->username ?? ''),
                $t->company ?? '',
                $t->phone ?? '',
                $t->email ?? '',
                self::POINT_TYPE_LABELS[$t->type] ?? $t->type,
                (int) $t->amount > 0 ? 'เพิ่ม' : 'ลด',
                (int) $t->amount,
                $t->reference_id ?? '',
                $t->description ?? '',
            ];
        }

        return XlsxExport::download($filename, [
            'ประวัติพอยท์' => [
                'headers' => ['วันที่-เวลา', 'รหัสลูกค้า', 'รหัสสมาชิก', 'ชื่อลูกค้า', 'บริษัท', 'เบอร์โทร', 'อีเมล', 'ประเภท', 'เพิ่ม/ลด', 'จำนวนแต้ม', 'เลขอ้างอิง', 'รายละเอียด'],
                'rows' => $rows,
            ],
        ]);
    }

    // ==========================================================
    // 🌟 แอดมินแก้ไขข้อมูลลูกค้า
    // ==========================================================
    public const COMPANY_TYPES = ['ร้านทอง', 'ร้านเพชรพลอยและอัญมณี', 'โรงรับจำนำ', 'โรงงาน/คลังสินค้า', 'สำนักงาน', 'อาคารและสิ่งปลูกสร้าง', 'บ้าน', 'อื่นๆ'];
    public const SERVICE_INTERESTS = ['ระบบสัญญาณกันขโมย', 'ระบบควบคุมการเข้า-ออก', 'ระบบสัญญาณเตือนอัคคีภัย', 'ระบบกล้องวงจรปิด', 'ประกันภัยอัญมณี ทองและทรัพย์สินมูลค่าสูง', 'ประกันวินาศภัยสิ่งปลูกสร้าง', 'ประกันวินาศภัยเพื่อการขนส่งสินค้ามูลค่าสูง', 'AEG Gold Cap-Lock', 'ตู้นิรภัยให้เช่า', 'ขนส่งสินค้ามูลค่าสูง'];

    public function edit($id)
    {
        $customer = DB::table('users')->where('id', $id)->where('role', 'customer')->first();
        abort_unless($customer, 404);
        $profile = DB::table('customer_profiles')->where('user_id', $id)->first();
        $selectedServices = [];
        if ($profile && !empty($profile->service_interesting)) {
            $decoded = json_decode($profile->service_interesting, true);
            $selectedServices = is_array($decoded) ? $decoded : [];
        }

        return view('admin.customers.edit', [
            'customer' => $customer,
            'profile' => $profile,
            'selectedServices' => $selectedServices,
            'companyTypes' => self::COMPANY_TYPES,
            'serviceOptions' => array_values(array_unique(array_merge(self::SERVICE_INTERESTS, $selectedServices))),
            'first_level_active_index' => 'customers',
            'second_level_active_index' => '',
            'third_level_active_index' => '',
        ]);
    }

    public function update(Request $request, $id)
    {
        $customer = DB::table('users')->where('id', $id)->where('role', 'customer')->first();
        abort_unless($customer, 404);

        // จัดฟอร์แมตเบอร์ / อีเมลก่อน validate
        $phone = preg_replace('/[^0-9+]/', '', (string) $request->phone);
        if (str_starts_with($phone, '+66')) {
            $phone = '0' . substr($phone, 3);
        } elseif (str_starts_with($phone, '66') && strlen($phone) == 11) {
            $phone = '0' . substr($phone, 2);
        }
        if (strlen($phone) == 9 && in_array(substr($phone, 0, 1), ['6', '8', '9'])) {
            $phone = '0' . $phone;
        }
        $request->merge(['phone' => $phone !== '' ? $phone : null, 'email' => mb_strtolower(trim((string) $request->email))]);

        $data = $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'email' => 'required|email|max:255|unique:users,email,' . $id,
            'phone' => ['nullable', 'regex:/^0[0-9]{8,9}$/', 'unique:users,phone,' . $id],
            'company' => 'nullable|string|max:255',
            'company_type' => 'nullable|string|max:255',
            'tax_id' => 'nullable|string|max:20',
            'branch' => 'nullable|string|max:100',
            'gender' => 'nullable|string|max:50',
            'birthday' => 'nullable|date',
            'address' => 'nullable|string|max:2000',
            'other' => 'nullable|string|max:2000',
            'service_interesting' => 'nullable|array',
            'service_interesting.*' => 'string|max:255',
            'is_active' => 'nullable|boolean',
        ], [
            'first_name.required' => 'กรุณากรอกชื่อ',
            'email.required' => 'กรุณากรอกอีเมล',
            'email.email' => 'รูปแบบอีเมลไม่ถูกต้อง',
            'email.unique' => 'อีเมลนี้มีบัญชีอื่นใช้อยู่แล้ว',
            'phone.regex' => 'รูปแบบเบอร์โทรไม่ถูกต้อง (ตัวอย่าง 0891234567)',
            'phone.unique' => 'เบอร์โทรนี้มีบัญชีอื่นใช้อยู่แล้ว',
            'tax_id.max' => 'เลขผู้เสียภาษียาวเกิน 20 ตัวอักษร',
        ]);

        $profileData = [
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'] ?? null,
            'phone' => $data['phone'] ?? null,
            'company' => $data['company'] ?? null,
            'company_type' => $data['company_type'] ?? null,
            'tax_id' => $data['tax_id'] ?? null,
            'branch' => $data['branch'] ?? null,
            'gender' => $data['gender'] ?? null,
            'birthday' => $data['birthday'] ?? null,
            'address' => $data['address'] ?? null,
            'other' => $data['other'] ?? null,
            'service_interesting' => json_encode(array_values($data['service_interesting'] ?? []), JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ];
        // ไม่เขียนคอลัมน์ที่ตารางไม่มี (กันพังบนฐานข้อมูลที่ยังไม่มีบางคอลัมน์)
        $cols = \Illuminate\Support\Facades\Schema::getColumnListing('customer_profiles');
        $profileData = array_intersect_key($profileData, array_flip($cols));

        DB::transaction(function () use ($id, $data, $profileData, $request, $customer) {
            DB::table('users')->where('id', $id)->update([
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'is_active' => $request->has('is_active') ? (bool) $request->is_active : (bool) ($customer->is_active ?? true),
                'updated_at' => now(),
            ]);
            if (DB::table('customer_profiles')->where('user_id', $id)->exists()) {
                DB::table('customer_profiles')->where('user_id', $id)->update($profileData);
            } else {
                DB::table('customer_profiles')->insert($profileData + ['user_id' => $id, 'created_at' => now()]);
            }
        });

        \Illuminate\Support\Facades\Log::info('Admin updated customer profile', ['customer_id' => (int) $id, 'admin_id' => Auth::id()]);

        return redirect()->route('admin.customers.show', $id)->with('success', 'บันทึกข้อมูลลูกค้าเรียบร้อยแล้ว');
    }
}
