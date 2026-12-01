@extends('../layout/' . $layout)

@section('subhead')
    <title>ประวัติพอยท์ลูกค้า - AEG Admin</title>
@endsection

@section('subcontent')
    <div class="intro-y flex flex-wrap items-center mt-10 gap-2">
        <h2 class="text-lg font-medium mr-auto">ประวัติพอยท์ลูกค้า (ได้รับ / ใช้ / ปรับเพิ่ม-ลด)</h2>
        <a href="{{ route('admin.customers') }}" class="btn btn-outline-secondary">
            <i data-lucide="arrow-left" class="w-4 h-4 mr-1"></i> กลับรายชื่อลูกค้า
        </a>
        <a href="{{ route('admin.customers.points-history.export', request()->query()) }}" class="btn btn-success text-white">
            <i data-lucide="download" class="w-4 h-4 mr-1"></i> Export Excel
        </a>
    </div>

    <div class="grid grid-cols-12 gap-4 mt-5">
        <div class="col-span-12 sm:col-span-4 box" style="padding: 15px;">
            <div class="text-slate-500 text-xs">จำนวนรายการ (ตามตัวกรอง)</div>
            <div class="text-2xl font-medium mt-1">{{ number_format($summary->cnt ?? 0) }}</div>
        </div>
        <div class="col-span-12 sm:col-span-4 box" style="padding: 15px;">
            <div class="text-slate-500 text-xs">แต้มที่เพิ่มรวม</div>
            <div class="text-2xl font-medium mt-1 text-success">+{{ number_format($summary->total_in ?? 0) }}</div>
        </div>
        <div class="col-span-12 sm:col-span-4 box" style="padding: 15px;">
            <div class="text-slate-500 text-xs">แต้มที่ลด/ใช้รวม</div>
            <div class="text-2xl font-medium mt-1 text-danger">-{{ number_format($summary->total_out ?? 0) }}</div>
        </div>
    </div>

    <form method="GET" class="intro-y box p-5 mt-5 flex flex-wrap gap-3 items-end">
        <div>
            <label class="form-label text-xs">ค้นหา</label>
            <input type="text" name="q" value="{{ request('q') }}" class="form-control w-64" placeholder="ชื่อ / เบอร์ / อีเมล / บริษัท / รายละเอียด">
        </div>
        <div>
            <label class="form-label text-xs">ประเภท</label>
            <select name="type" class="form-select w-48">
                <option value="">ทั้งหมด</option>
                @foreach($typeLabels as $k => $v)
                    <option value="{{ $k }}" @selected(request('type') === $k)>{{ $v }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="form-label text-xs">เพิ่ม / ลด</label>
            <select name="direction" class="form-select w-40">
                <option value="">ทั้งหมด</option>
                <option value="in" @selected(request('direction') === 'in')>เพิ่มแต้ม</option>
                <option value="out" @selected(request('direction') === 'out')>ลด/ใช้แต้ม</option>
            </select>
        </div>
        <div>
            <label class="form-label text-xs">ตั้งแต่วันที่</label>
            <input type="date" name="from" value="{{ request('from') }}" class="form-control">
        </div>
        <div>
            <label class="form-label text-xs">ถึงวันที่</label>
            <input type="date" name="to" value="{{ request('to') }}" class="form-control">
        </div>
        @if(request('customer_id'))
            <input type="hidden" name="customer_id" value="{{ request('customer_id') }}">
        @endif
        <button class="btn btn-primary">กรอง</button>
        <a href="{{ route('admin.customers.points-history') }}" class="btn btn-outline-secondary">ล้าง</a>
    </form>

    <div class="intro-y box p-5 mt-5 overflow-auto">
        <table class="table table-report -mt-2 w-full">
            <thead>
                <tr>
                    <th class="whitespace-nowrap">วันที่-เวลา</th>
                    <th class="whitespace-nowrap">ลูกค้า</th>
                    <th class="whitespace-nowrap">ประเภท</th>
                    <th class="text-right whitespace-nowrap">แต้ม</th>
                    <th class="whitespace-nowrap">รายละเอียด</th>
                </tr>
            </thead>
            <tbody>
                @forelse($transactions as $t)
                    @php $name = trim(($t->first_name ?? '') . ' ' . ($t->last_name ?? '')) ?: ($t->username ?? '-'); @endphp
                    <tr class="intro-x">
                        <td class="whitespace-nowrap">{{ \Carbon\Carbon::parse($t->created_at)->format('d/m/Y H:i') }}</td>
                        <td>
                            <a href="{{ route('admin.customers.show', $t->user_id) }}" class="font-medium whitespace-nowrap text-primary">{{ $name }}</a>
                            <div class="text-slate-500 text-xs whitespace-nowrap mt-0.5">
                                CUS-{{ str_pad($t->user_id, 5, '0', STR_PAD_LEFT) }}{{ $t->phone ? ' · ' . $t->phone : '' }}{{ $t->company ? ' · ' . $t->company : '' }}
                            </div>
                        </td>
                        <td class="whitespace-nowrap">
                            @if($t->type === 'earn') <span class="text-success">{{ $typeLabels['earn'] }}</span>
                            @elseif($t->type === 'redeem') <span class="text-danger">{{ $typeLabels['redeem'] }}</span>
                            @else <span class="text-slate-600">{{ $typeLabels[$t->type] ?? $t->type }}</span>
                            @endif
                        </td>
                        <td class="text-right font-medium whitespace-nowrap {{ $t->amount < 0 ? 'text-danger' : 'text-success' }}">
                            {{ $t->amount > 0 ? '+' : '' }}{{ number_format($t->amount) }}
                        </td>
                        <td class="text-slate-600" style="min-width: 260px;">
                            {{ $t->description ?: '-' }}
                            @if($t->reference_id)
                                <div class="text-slate-400 text-xs mt-0.5">อ้างอิง: {{ $t->reference_id }}</div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center text-slate-400 py-6">ไม่พบรายการตามตัวกรอง</td></tr>
                @endforelse
            </tbody>
        </table>
        <div class="mt-4">{{ $transactions->links() }}</div>
    </div>
@endsection
