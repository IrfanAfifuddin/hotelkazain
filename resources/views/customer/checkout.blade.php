@extends('layouts.booking')

@section('title', 'Isi Data Diri')
@section('step', '2')
@section('back_label', 'Ketersediaan')
@section('back_url', route('customer.availability'))

@section('content')
    <div class="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-10 sm:py-14">

        <p class="text-xs sm:text-sm font-semibold tracking-[0.3em] text-gold">LANGKAH 2</p>
        <h1 class="mt-2 text-2xl sm:text-3xl font-semibold text-gray-900">Isi Data Diri</h1>

        {{-- Jika data pemesanan tidak ada / tidak valid --}}
        <div id="invalidBooking" class="hidden mt-8 bg-white border border-black/5 rounded-2xl shadow-sm p-8 text-center">
            <p class="text-gray-700">Data pemesanan tidak ditemukan. Silakan pilih tanggal dan kamar terlebih dahulu.</p>
            <a href="{{ route('customer.availability') }}" class="btn-gold mt-5 px-7 py-3 text-sm">Cek Ketersediaan</a>
        </div>

        <div id="checkoutContent" class="hidden mt-8 grid gap-8 lg:grid-cols-[1fr_380px] items-start">

            {{-- ===================== FORM ===================== --}}
            <form id="checkoutForm" novalidate class="space-y-6">
                <div id="timePassedNotice" @class(['rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900', 'hidden' => ! $checkInPassed]) role="alert">
                    <p>{{ \App\Services\AvailabilityService::CHECK_IN_PASSED_MESSAGE }}</p>
                    <a data-time-passed-link href="{{ route('customer.availability') }}" class="mt-2 inline-block font-semibold underline">Pilih jam lain</a>
                </div>
                <p id="serverError" class="hidden rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700" role="alert"></p>

                <div class="bg-white border border-black/5 rounded-2xl shadow-sm">
                    <div class="px-6 pt-6">
                        <p class="text-xs font-semibold tracking-[0.2em] text-gold uppercase">Data Tamu</p>
                        <h2 class="font-display mt-1 text-xl font-semibold text-gray-900">Informasi Pemesan</h2>
                    </div>

                    <div class="p-6 space-y-5">
                        @php
                            $fields = [
                                ['name' => 'customer_name', 'label' => 'Nama Lengkap', 'type' => 'text', 'placeholder' => 'Nama lengkap sesuai identitas', 'autocomplete' => 'name',
                                 'icon' => '<circle cx="12" cy="8" r="5" /><path d="M20 21a8 8 0 0 0-16 0" />'],
                                ['name' => 'phone_number', 'label' => 'Nomor Telepon', 'type' => 'tel', 'placeholder' => 'Contoh: 08123456789', 'autocomplete' => 'tel',
                                 'icon' => '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.91.34 1.85.57 2.81.7A2 2 0 0 1 22 16.92z" />'],
                                ['name' => 'email', 'label' => 'Alamat Email', 'type' => 'email', 'placeholder' => 'nama@email.com', 'autocomplete' => 'email',
                                 'icon' => '<rect width="20" height="16" x="2" y="4" rx="2" /><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7" />'],
                            ];
                        @endphp

                        @foreach ($fields as $field)
                            <div>
                                <label for="{{ $field['name'] }}" class="block font-medium text-gray-800">
                                    {{ $field['label'] }} <span class="text-gray-400">*</span>
                                </label>
                                <div class="mt-2 relative">
                                    <svg class="w-5 h-5 absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">{!! $field['icon'] !!}</svg>
                                    <input id="{{ $field['name'] }}" name="{{ $field['name'] }}" type="{{ $field['type'] }}"
                                           placeholder="{{ $field['placeholder'] }}" autocomplete="{{ $field['autocomplete'] }}" required
                                           @if ($field['type'] === 'tel') inputmode="tel" minlength="10" maxlength="15" pattern="[0-9]{10,15}" title="Nomor telepon harus berupa angka antara 10 sampai 15 digit" @endif
                                           class="w-full pl-11 pr-4 py-3 bg-[#FCFAF7] border border-gray-200 rounded-xl text-gray-900 placeholder:text-gray-400 focus:outline-none focus:bg-white focus:ring-2 focus:ring-[#A8844F]/40 focus:border-[#A8844F] transition">
                                </div>
                                <p data-error-for="{{ $field['name'] }}" class="hidden mt-1.5 text-sm text-red-600"></p>
                            </div>
                        @endforeach

                        <label class="flex items-start gap-3 pt-1 cursor-pointer">
                            <input type="checkbox" id="agree_terms" name="agree_terms" value="1" class="mt-1 w-4 h-4 accent-[#A8844F]">
                            <span class="text-gray-700">
                                Saya menyetujui <button type="button" data-legal-open="termsModal" aria-haspopup="dialog" class="underline font-medium text-gray-900 hover:text-gold">Syarat dan Ketentuan</button>
                                serta <button type="button" data-legal-open="privacyModal" aria-haspopup="dialog" class="underline font-medium text-gray-900 hover:text-gold">Kebijakan Privasi</button> Kazain Hotel.
                            </span>
                        </label>

                        <div class="flex items-start gap-3 px-4 py-3 bg-sand rounded-xl text-sm text-gray-700">
                            <svg class="w-5 h-5 shrink-0 text-gold" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10" /><path d="M12 16v-4" /><path d="M12 8h.01" /></svg>
                            <span>Kode booking akan dikirimkan ke alamat email yang Anda isi di atas.</span>
                        </div>
                    </div>
                </div>

                {{-- Metode pembayaran --}}
                <div class="bg-white border border-black/5 rounded-2xl shadow-sm p-6">
                    <p class="text-xs font-semibold tracking-[0.2em] text-gold uppercase">Pembayaran</p>
                    <p class="font-display mt-1 text-xl font-semibold text-gray-900">Metode Pembayaran</p>
                    <div class="mt-4 p-4 bg-gray-50 border border-gray-200 rounded-lg flex items-center gap-3">
                        <div class="p-2 bg-white rounded-full border shadow-sm">
                            <svg class="w-5 h-5 text-gray-600" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M3 22h18" /><path d="M6 18v-7" /><path d="M10 18v-7" /><path d="M14 18v-7" /><path d="M18 18v-7" /><path d="m12 2 8 5H4z" /></svg>
                        </div>
                        <div>
                            <p class="font-medium text-gray-800">Virtual Account</p>
                            <p class="text-xs text-gray-500">Bayar via m-banking, internet banking, atau ATM</p>
                        </div>
                    </div>
                    <!-- Hidden input agar tetap terkirim ke request Controller -->
                    <input type="hidden" name="payment_method" value="Virtual Account">
                </div>

                <button type="submit" id="submitButton" disabled
                        class="w-full py-4 rounded-full text-base font-semibold uppercase tracking-wide transition bg-gray-200 text-gray-400 cursor-not-allowed">
                    Lanjut ke Pembayaran &rarr;
                </button>
            </form>

            {{-- ===================== RINGKASAN ===================== --}}
            <aside class="bg-white border border-black/5 rounded-2xl shadow-sm overflow-hidden lg:sticky lg:top-24">
                <div id="summaryPhoto" class="h-44 bg-gray-100 flex flex-col items-center justify-center gap-2 text-gray-400">
                    <svg class="w-8 h-8" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><rect width="18" height="18" x="3" y="3" rx="2" /><circle cx="9" cy="9" r="2" /><path d="m21 15-3.09-3.09a2 2 0 0 0-2.82 0L6 21" /></svg>
                    <span class="text-sm tracking-wider">FOTO KAMAR</span>
                </div>
                <div class="p-6">
                    <p class="text-xs font-semibold tracking-[0.2em] text-gold uppercase">Ringkasan Pesanan</p>
                    <p id="summaryRooms" class="font-display mt-1 text-xl font-semibold text-gray-900">-</p>
                    <dl class="mt-4 space-y-3 text-sm">
                        <div class="flex justify-between gap-4"><dt class="text-gray-500">Check-in</dt><dd id="summaryCheckIn" class="text-right text-gray-900">-</dd></div>
                        <div class="flex justify-between gap-4"><dt class="text-gray-500">Check-out</dt><dd id="summaryCheckOut" class="text-right text-gray-900">-</dd></div>
                        <div class="flex justify-between gap-4"><dt class="text-gray-500">Durasi</dt><dd id="summaryDuration" class="text-right text-gray-900">-</dd></div>
                        <div class="flex justify-between gap-4"><dt class="text-gray-500">Tamu</dt><dd id="summaryGuests" class="text-right text-gray-900">-</dd></div>
                    </dl>
                    <div class="mt-5 -mx-6 -mb-6 px-6 py-5 bg-ink text-white flex items-end justify-between gap-4">
                        <div>
                            <p class="font-medium">Total Harga</p>
                            <p class="text-xs text-white/60">Bayar Penuh (Lunas)</p>
                        </div>
                        <p id="summaryTotal" class="text-2xl font-bold">-</p>
                    </div>
                </div>
            </aside>
        </div>
    </div>

    {{-- ===================== POPUP SYARAT & KEBIJAKAN (di luar form) ===================== --}}
    @php
        $legalModals = [
            'termsModal' => 'Syarat dan Ketentuan',
            'privacyModal' => 'Kebijakan Privasi',
        ];
    @endphp
    @foreach ($legalModals as $modalId => $modalTitle)
        <dialog id="{{ $modalId }}" data-legal-modal aria-labelledby="{{ $modalId }}Title"
                class="m-auto w-[calc(100%-2rem)] max-w-2xl rounded-2xl border border-black/5 bg-white p-0 text-gray-800 shadow-2xl backdrop:bg-black/50">
            <div class="flex max-h-[85vh] flex-col">
                <div class="flex items-start justify-between gap-4 border-b border-gray-100 px-6 py-4">
                    <h2 id="{{ $modalId }}Title" class="font-display text-xl font-semibold text-gray-900">{{ $modalTitle }}</h2>
                    <button type="button" data-legal-close aria-label="Tutup" class="-mr-2 flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-gray-500 hover:bg-gray-100 hover:text-gray-900">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                    </button>
                </div>

                <div class="space-y-5 overflow-y-auto px-6 py-5 text-[15px] leading-relaxed text-gray-700">
                    @if ($modalId === 'termsModal')
                        <section>
                            <h3 class="font-semibold text-gray-900">1. Pemesanan</h3>
                            <ul class="mt-2 list-disc space-y-1.5 pl-5">
                                <li>Pemesanan melalui website tersedia dalam dua jenis: Short Time (5 atau 8 jam) dan Full Day.</li>
                                <li>Full Day: check-in mulai pukul 14.00 dan check-out paling lambat pukul 12.00 pada hari terakhir menginap. Short Time: jam check-out mengikuti jam check-in yang dipilih ditambah durasinya.</li>
                                <li>Setiap kamar dapat dihuni maksimal 2 tamu.</li>
                                <li>Ingin check-in lebih awal? Konfirmasi dulu ke resepsionis. Check-in lebih awal tergantung ketersediaan kamar.</li>
                                <li>Jam check-in harus lebih besar dari waktu saat ini (zona waktu WIB).</li>
                            </ul>
                        </section>
                        <section>
                            <h3 class="font-semibold text-gray-900">2. Pembayaran</h3>
                            <ul class="mt-2 list-disc space-y-1.5 pl-5">
                                <li>Pembayaran dilakukan penuh (lunas) melalui Virtual Account (transfer bank) yang diproses oleh Midtrans.</li>
                                <li>Batas pembayaran maksimal 20 menit dan tidak melewati waktu check-in. Jika check-in kurang dari 20 menit lagi, waktu bayar menjadi lebih singkat.</li>
                                <li>Pemesanan yang tidak dibayar sampai batas waktu berakhir akan kedaluwarsa dan kamar dilepas kembali.</li>
                                <li>Kode booking dikirimkan ke alamat email yang Anda isi setelah pembayaran dikonfirmasi.</li>
                            </ul>
                        </section>
                        <section>
                            <h3 class="font-semibold text-gray-900">3. Pembatalan dan pengembalian dana</h3>
                            <ul class="mt-2 list-disc space-y-1.5 pl-5">
                                <li>Pemesanan yang sudah dibayar tidak dapat dibatalkan dan dana tidak dapat dikembalikan. Mohon pastikan tanggal, jam, dan tipe kamar sudah sesuai sebelum membayar.</li>
                                <li>Pengecualian: jika pembayaran baru diterima setelah batas waktu bayar berakhir, atau kamar yang dipesan sudah terisi pemesanan lain, pemesanan tersebut tidak dikonfirmasi dan ditandai untuk pengembalian dana. Pengembalian dana diproses secara manual oleh pihak hotel.</li>
                                <li>Untuk menanyakan pengembalian dana, hubungi resepsionis melalui WhatsApp 0821-4233-1906 dengan menyertakan kode pemesanan Anda.</li>
                            </ul>
                        </section>
                        <section>
                            <h3 class="font-semibold text-gray-900">4. Selama menginap</h3>
                            <ul class="mt-2 list-disc space-y-1.5 pl-5">
                                <li>Tamu wajib menitipkan KTP asli kepada resepsionis saat check-in sebagai deposit. KTP dikembalikan saat check-out.</li>
                                <li>Silakan konfirmasi terlebih dahulu ke resepsionis sebelum membawa tamu dari luar masuk ke kamar.</li>
                                <li>Tersedia parkir gratis untuk sepeda motor. Parkir untuk mobil belum tersedia.</li>
                                <li>Kazain Hotel tidak menyediakan sarapan.</li>
                            </ul>
                        </section>
                    @else
                        <section>
                            <h3 class="font-semibold text-gray-900">1. Data yang kami kumpulkan</h3>
                            <p class="mt-2">Saat Anda memesan, kami menyimpan:</p>
                            <ul class="mt-2 list-disc space-y-1.5 pl-5">
                                <li>Nama lengkap, nomor telepon, dan alamat email.</li>
                                <li>Data pemesanan: kamar, tanggal dan jam check-in dan check-out, jumlah tamu, total harga, serta status pembayaran dan kode booking.</li>
                            </ul>
                            <p class="mt-2">Kami tidak meminta password atau data kartu pembayaran di website ini. Pembayaran dilakukan di halaman Midtrans.</p>
                        </section>
                        <section>
                            <h3 class="font-semibold text-gray-900">2. Penggunaan data</h3>
                            <ul class="mt-2 list-disc space-y-1.5 pl-5">
                                <li>Memproses dan mengonfirmasi pemesanan Anda.</li>
                                <li>Membuat transaksi pembayaran dan memeriksa statusnya.</li>
                                <li>Mengirim kode booking ke email Anda.</li>
                                <li>Menghubungi Anda terkait pemesanan, termasuk pengembalian dana bila berlaku.</li>
                                <li>Penyusunan laporan penjualan hotel.</li>
                            </ul>
                        </section>
                        <section>
                            <h3 class="font-semibold text-gray-900">3. Pihak yang menerima data</h3>
                            <ul class="mt-2 list-disc space-y-1.5 pl-5">
                                <li>Midtrans (penyedia pembayaran): menerima nama, email, nomor telepon, dan rincian kamar serta nominal untuk membuat transaksi Virtual Account.</li>
                                <li>Layanan pengiriman email yang digunakan hotel: menerima alamat email Anda untuk mengirim kode booking.</li>
                                <li>Petugas Kazain Hotel (admin dan resepsionis): dapat melihat data pemesanan untuk melayani Anda.</li>
                            </ul>
                        </section>
                        <section>
                            <h3 class="font-semibold text-gray-900">4. Penyimpanan di peramban Anda</h3>
                            <ul class="mt-2 list-disc space-y-1.5 pl-5">
                                <li>Isian nama, telepon, dan email disimpan sementara di sessionStorage peramban agar tidak hilang saat Anda kembali ke langkah sebelumnya. Data ini dihapus setelah pemesanan dibuat atau tab ditutup.</li>
                                <li>Nomor pesanan yang belum dibayar disimpan di localStorage agar Anda dapat kembali ke halaman pembayaran. Data ini dihapus setelah pembayaran selesai.</li>
                                <li>Website memakai cookie sesi untuk keamanan formulir.</li>
                            </ul>
                        </section>
                        <section>
                            <h3 class="font-semibold text-gray-900">5. Pertanyaan tentang data Anda</h3>
                            <p class="mt-2">Hubungi resepsionis melalui WhatsApp 0821-4233-1906.</p>
                        </section>
                    @endif
                </div>

                <div class="border-t border-gray-100 px-6 py-4 text-right">
                    <button type="button" data-legal-close class="rounded-full bg-gray-900 px-6 py-2.5 text-sm font-semibold text-white hover:bg-gray-800">Tutup</button>
                </div>
            </div>
        </dialog>
    @endforeach
@endsection

@push('scripts')
    @include('customer.partials.booking-data')
    <script>
        (function () {
            const KB = window.KazainBooking;
            const AVAILABILITY_URL = @json(route('customer.availability'));
            const BOOKING_URL = @json(route('customer.bookings.store'));

            const booking = KB.parse();
            if (!booking) {
                document.getElementById('invalidBooking').classList.remove('hidden');
                return;
            }
            document.getElementById('checkoutContent').classList.remove('hidden');

            // Tombol kembali membawa pilihan sebelumnya
            const query = KB.bookingQuery(booking);
            document.getElementById('backLink').href = `${AVAILABILITY_URL}?${query}`;

            const timePassedNotice = document.getElementById('timePassedNotice');
            timePassedNotice.querySelector('[data-time-passed-link]').href = `${AVAILABILITY_URL}?${query}`;
            function showTimePassed() {
                timePassedNotice.classList.remove('hidden');
                timePassedNotice.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
            if (booking.start <= new Date()) {
                timePassedNotice.classList.remove('hidden');
            }

            // ---------- Ringkasan ----------
            document.getElementById('summaryRooms').textContent = booking.roomsText;
            document.getElementById('summaryCheckIn').textContent = KB.formatDateTime(booking.start);
            document.getElementById('summaryCheckOut').textContent = KB.formatDateTime(booking.end);
            document.getElementById('summaryDuration').textContent = booking.durationText;
            document.getElementById('summaryGuests').textContent = `${booking.guests} orang`;
            document.getElementById('summaryTotal').textContent = KB.rupiah(booking.total);
            if (booking.image) {
                document.getElementById('summaryPhoto').innerHTML = `<img src="${booking.image}" alt="Foto kamar" class="w-full h-full object-cover">`;
            }

            // ---------- Validasi form ----------
            const form = document.getElementById('checkoutForm');
            const submitButton = document.getElementById('submitButton');
            const touched = {};

            const rules = {
                customer_name: (v) => /^[a-zA-Z\s]+$/.test(v.trim()) ? '' : 'Nama customer hanya boleh berisi huruf dan spasi.',
                phone_number: (v) => /^\d{10,15}$/.test(v.replace(/[\s-]/g, '')) ? '' : 'Nomor telepon harus antara 10 sampai 15 digit. Contoh: 08123456789',
                email: (v) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.trim()) ? '' : 'Format email tidak valid. Contoh: nama@email.com',
            };

            function validate(showAll = false) {
                let valid = true;
                Object.entries(rules).forEach(([name, rule]) => {
                    const input = form.elements[name];
                    const message = rule(input.value);
                    const errorEl = form.querySelector(`[data-error-for="${name}"]`);
                    const show = message && (touched[name] || showAll);
                    errorEl.textContent = message;
                    errorEl.classList.toggle('hidden', !show);
                    input.classList.toggle('border-red-400', !!show);
                    if (message) valid = false;
                });
                if (!form.elements.agree_terms.checked) valid = false;
                if (!form.querySelector('input[name="payment_method"]').value) valid = false;

                submitButton.disabled = !valid;
                submitButton.className = valid
                    ? 'btn-gold w-full py-4 text-base'
                    : 'w-full py-4 rounded-full text-base font-semibold uppercase tracking-wide transition bg-gray-200 text-gray-400 cursor-not-allowed';
                return valid;
            }

            // Simpan isian data diri sementara agar tidak hilang saat kembali ke cek ketersediaan
            const DRAFT_KEY = 'kazain_checkout_draft';
            const SUBMITTED_KEY = 'kazain_checkout_submitted';
            const draftFields = Object.keys(rules);
            const readDraft = () => {
                try {
                    return JSON.parse(sessionStorage.getItem(DRAFT_KEY)) || {};
                } catch (e) {
                    return {};
                }
            };
            const saveDraft = () => {
                try {
                    const draft = {};
                    draftFields.forEach((name) => { draft[name] = form.elements[name].value; });
                    sessionStorage.setItem(DRAFT_KEY, JSON.stringify(draft));
                } catch (e) {}
            };
            const savedDraft = readDraft();
            draftFields.forEach((name) => {
                if (typeof savedDraft[name] === 'string') {
                    form.elements[name].value = savedDraft[name];
                }
            });

            Object.keys(rules).forEach((name) => {
                form.elements[name].addEventListener('blur', () => { touched[name] = true; validate(); });
                form.elements[name].addEventListener('input', () => { saveDraft(); validate(); });
            });
            form.addEventListener('change', () => validate());
            validate();

            // Halaman dipulihkan dari cache browser (tombol kembali) setelah booking dibuat:
            // muat ulang agar form tidak bisa dikirim dua kali.
            try { sessionStorage.removeItem(SUBMITTED_KEY); } catch (e) {}
            window.addEventListener('pageshow', (event) => {
                if (event.persisted && sessionStorage.getItem(SUBMITTED_KEY)) {
                    sessionStorage.removeItem(SUBMITTED_KEY);
                    window.location.href = `${AVAILABILITY_URL}?${query}`;
                }
            });

            // ---------- Submit ----------
            form.addEventListener('submit', async (e) => {
                e.preventDefault();
                if (!validate(true)) return;

                const serverError = document.getElementById('serverError');
                serverError.classList.add('hidden');
                submitButton.disabled = true;
                submitButton.textContent = 'Menyiapkan pembayaran...';

                try {
                    const response = await fetch(BOOKING_URL, {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        },
                        body: JSON.stringify({
                            room_quantities: booking.roomQuantities,
                            customer_name: form.elements.customer_name.value.trim(),
                            phone_number: form.elements.phone_number.value.replace(/[\s-]/g, ''),
                            email: form.elements.email.value.trim(),
                            booking_type: booking.bookingType,
                            check_in_date: booking.date,
                            check_in_time: booking.time,
                            duration_hours: booking.duration,
                            payment_method: form.querySelector('input[name="payment_method"]').value,
                            agree_terms: form.elements.agree_terms.checked,
                        }),
                    });
                    const result = await response.json();

                    if (!response.ok) {
                        if (response.status === 422 && result.errors && result.errors.check_in_time) {
                            showTimePassed();
                            submitButton.disabled = false;
                            submitButton.textContent = 'Lanjut ke Pembayaran →';
                            return;
                        }
                        const validationMessages = Object.values(result.errors || {}).flat();
                        throw new Error(validationMessages.join(' ') || result.message || 'Booking gagal dibuat.');
                    }

                    try {
                        sessionStorage.removeItem(DRAFT_KEY);
                        sessionStorage.setItem(SUBMITTED_KEY, '1');
                    } catch (e) {}
                    try {
                        const pageUrl = new URL(result.data.payment.payment_page_url, window.location.origin);
                        localStorage.setItem('kazain_pending_order', pageUrl.pathname.split('/').filter(Boolean).pop());
                    } catch (e) {}
                    window.location.replace(result.data.payment.payment_page_url);
                } catch (error) {
                    serverError.textContent = error.message || 'Booking gagal dibuat. Silakan coba kembali.';
                    serverError.classList.remove('hidden');
                    serverError.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    submitButton.disabled = false;
                    submitButton.textContent = 'Lanjut ke Pembayaran →';
                }
            });
        })();
    </script>
    <script>
        (function () {
            let opener = null;
            const dialogs = document.querySelectorAll('dialog[data-legal-modal]');

            document.querySelectorAll('[data-legal-open]').forEach((trigger) => {
                trigger.addEventListener('click', (event) => {
                    event.preventDefault();
                    const dialog = document.getElementById(trigger.dataset.legalOpen);
                    if (!dialog) return;
                    opener = trigger;
                    dialog.showModal();
                });
            });

            dialogs.forEach((dialog) => {
                dialog.querySelectorAll('[data-legal-close]').forEach((button) => {
                    button.addEventListener('click', () => dialog.close());
                });
                dialog.addEventListener('click', (event) => {
                    if (event.target === dialog) dialog.close();
                });
                dialog.addEventListener('close', () => {
                    if (opener) opener.focus({ preventScroll: true });
                    opener = null;
                });
            });
        })();
    </script>
@endpush