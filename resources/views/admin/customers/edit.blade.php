@extends('../layout/' . $layout)

@section('subhead')
    <title>แก้ไขข้อมูลลูกค้า - AEG Admin</title>
@endsection

@php
    $pf = $profile ?? null;
    $val = fn ($field, $default = '') => old($field, $pf->{$field} ?? $default);
    $currentType = old('company_type', $pf->company_type ?? '');
    $checked = old('service_interesting', $selectedServices);
@endphp

@section('subcontent')
    <div class="intro-y flex items-center mt-10">
        <h2 class="text-lg font-medium mr-auto">แก้ไขข้อมูลลูกค้า: CUS-{{ str_pad($customer->id, 5, '0', STR_PAD_LEFT) }}</h2>
        <a href="{{ route('admin.customers.show', $customer->id) }}" class="btn btn-outline-secondary">
            <i data-lucide="arrow-left" class="w-4 h-4 mr-1"></i> กลับ
        </a>
    </div>

    @if ($errors->any())
        <div class="alert alert-danger show mt-5">
            @foreach ($errors->all() as $e)<div>{{ $e }}</div>@endforeach
        </div>
    @endif

    <form method="POST" action="{{ route('admin.customers.update', $customer->id) }}" class="intro-y box p-5 mt-5">
        @csrf
        <div class="font-medium text-base border-b border-slate-200/60 pb-3 mb-4">ข้อมูลบัญชี</div>
        <div class="grid grid-cols-12 gap-4">
            <div class="col-span-12 sm:col-span-6">
                <label class="form-label">ชื่อ <span style="color:#dc2626">*</span></label>
                <input type="text" name="first_name" class="form-control" value="{{ $val('first_name') }}" required>
            </div>
            <div class="col-span-12 sm:col-span-6">
                <label class="form-label">นามสกุล</label>
                <input type="text" name="last_name" class="form-control" value="{{ $val('last_name') }}">
            </div>
            <div class="col-span-12 sm:col-span-6">
                <label class="form-label">อีเมล <span style="color:#dc2626">*</span></label>
                <input type="email" name="email" class="form-control" value="{{ old('email', $customer->email) }}" required>
            </div>
            <div class="col-span-12 sm:col-span-6">
                <label class="form-label">เบอร์โทรศัพท์ (ใช้เข้าสู่ระบบ)</label>
                <input type="tel" name="phone" class="form-control" value="{{ old('phone', $customer->phone) }}" placeholder="0891234567">
                <div class="text-xs text-slate-500 mt-1">ถ้าเปลี่ยนเบอร์ ลูกค้าต้องใช้เบอร์ใหม่ในการเข้าสู่ระบบครั้งถัดไป</div>
            </div>
            <div class="col-span-12">
                <label class="flex items-center cursor-pointer">
                    <input type="hidden" name="is_active" value="0">
                    <input type="checkbox" name="is_active" value="1" class="form-check-input border mr-2" {{ old('is_active', $customer->is_active ?? 1) ? 'checked' : '' }}>
                    เปิดใช้งานบัญชีนี้ (ปิด = ลูกค้าเข้าสู่ระบบไม่ได้)
                </label>
            </div>
        </div>

        <div class="font-medium text-base border-b border-slate-200/60 pb-3 mb-4 mt-8">ข้อมูลบริษัท / ใบกำกับภาษี</div>
        <div class="grid grid-cols-12 gap-4">
            <div class="col-span-12 sm:col-span-6">
                <label class="form-label">ชื่อบริษัท</label>
                <input type="text" name="company" class="form-control" value="{{ $val('company') }}">
            </div>
            <div class="col-span-12 sm:col-span-6">
                <label class="form-label">ประเภทธุรกิจ</label>
                <select name="company_type" class="form-select">
                    <option value="">-- ไม่ระบุ --</option>
                    @foreach($companyTypes as $ct)
                        <option value="{{ $ct }}" @selected($currentType === $ct)>{{ $ct }}</option>
                    @endforeach
                    @if($currentType && !in_array($currentType, $companyTypes, true))
                        <option value="{{ $currentType }}" selected>{{ $currentType }}</option>
                    @endif
                </select>
            </div>
            <div class="col-span-12 sm:col-span-6">
                <label class="form-label">เลขผู้เสียภาษี</label>
                <input type="text" name="tax_id" class="form-control" maxlength="20" value="{{ $val('tax_id') }}">
            </div>
            <div class="col-span-12 sm:col-span-6">
                <label class="form-label">สาขา</label>
                <input type="text" name="branch" class="form-control" maxlength="100" value="{{ $val('branch') }}" placeholder="เช่น สำนักงานใหญ่ / 00001">
            </div>
        </div>

        <div class="font-medium text-base border-b border-slate-200/60 pb-3 mb-4 mt-8">ข้อมูลส่วนตัว</div>
        <div class="grid grid-cols-12 gap-4">
            <div class="col-span-12 sm:col-span-6">
                <label class="form-label">เพศ</label>
                <input type="text" name="gender" class="form-control" list="genderList" value="{{ $val('gender') }}">
                <datalist id="genderList"><option value="ชาย"><option value="หญิง"><option value="อื่น ๆ"></datalist>
            </div>
            <div class="col-span-12 sm:col-span-6">
                <label class="form-label">วันเกิด</label>
                <input type="date" name="birthday" class="form-control" value="{{ old('birthday', !empty($pf->birthday) ? \Carbon\Carbon::parse($pf->birthday)->format('Y-m-d') : '') }}">
            </div>
            <div class="col-span-12">
                <label class="form-label">ที่อยู่ (ในโปรไฟล์)</label>
                <textarea name="address" class="form-control" rows="2">{{ $val('address') }}</textarea>
                <div class="text-xs text-slate-500 mt-1">ที่อยู่สำหรับเข้าบริการ/จัดส่งที่ลูกค้าบันทึกในแอปแสดงอยู่ในหน้ารายละเอียดลูกค้า</div>
            </div>
            <div class="col-span-12">
                <label class="form-label">บริการที่สนใจ</label>
                <div class="grid grid-cols-12 gap-2">
                    @foreach($serviceOptions as $i => $svc)
                        <label class="col-span-12 sm:col-span-6 flex items-center cursor-pointer">
                            <input type="checkbox" name="service_interesting[]" value="{{ $svc }}" class="form-check-input border mr-2" {{ in_array($svc, (array) $checked, true) ? 'checked' : '' }}>
                            {{ $svc }}
                        </label>
                    @endforeach
                </div>
            </div>
            <div class="col-span-12">
                <label class="form-label">ข้อมูลอื่น ๆ</label>
                <textarea name="other" class="form-control" rows="2">{{ $val('other') }}</textarea>
            </div>
        </div>

        <div class="flex justify-end gap-2 mt-8" style="display:flex; justify-content:flex-end; gap:8px;">
            <a href="{{ route('admin.customers.show', $customer->id) }}" class="btn btn-outline-secondary w-24">ยกเลิก</a>
            <button type="submit" class="btn btn-primary w-32">บันทึก</button>
        </div>
    </form>
@endsection
