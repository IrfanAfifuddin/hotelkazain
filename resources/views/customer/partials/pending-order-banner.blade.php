<div id="pendingOrderBanner" class="hidden fixed inset-x-4 bottom-4 z-50 mx-auto max-w-xl rounded-2xl border border-[#EADFCB] bg-white p-4 shadow-xl" role="status">
    <p class="text-sm font-semibold text-gray-900">Anda punya pesanan yang belum dibayar</p>
    <p class="mt-1 text-sm text-gray-600"><span id="pendingOrderRoom"></span> &middot; sisa <span id="pendingOrderTimer" class="font-semibold tabular-nums">--:--</span></p>
    <a id="pendingOrderLink" href="#" class="btn-gold mt-3 w-full py-3 text-sm">Lanjutkan Pembayaran</a>
</div>

@push('scripts')
    <script>
        (function () {
            const KEY = 'kazain_pending_order';
            const banner = document.getElementById('pendingOrderBanner');
            const orderId = localStorage.getItem(KEY);
            if (!banner || !orderId) { return; }

            const statusUrl = @json(url('/payment')) + '/' + encodeURIComponent(orderId) + '/status';
            const pad = (n) => String(n).padStart(2, '0');
            let timer = null;

            const clearOrder = () => {
                localStorage.removeItem(KEY);
                banner.classList.add('hidden');
                if (timer) { clearInterval(timer); }
            };

            async function load() {
                let data;
                try {
                    const response = await fetch(statusUrl, { headers: { 'Accept': 'application/json' }, cache: 'no-store' });
                    if (response.status === 404) { return clearOrder(); }
                    if (!response.ok) { return; }
                    data = await response.json();
                } catch (e) {
                    return;
                }

                if (data.payment_status !== 'Pending' || data.remaining_seconds <= 0) { return clearOrder(); }

                const deadline = performance.now() + data.remaining_seconds * 1000;
                document.getElementById('pendingOrderRoom').textContent = data.room_label || 'Kamar';
                document.getElementById('pendingOrderLink').setAttribute('href', data.payment_page_url);
                banner.classList.remove('hidden');

                if (timer) { clearInterval(timer); }
                timer = setInterval(() => {
                    const remaining = Math.max(0, Math.round((deadline - performance.now()) / 1000));
                    document.getElementById('pendingOrderTimer').textContent = `${pad(Math.floor(remaining / 60))}:${pad(remaining % 60)}`;
                    if (remaining <= 0) {
                        clearInterval(timer);
                        load();
                    }
                }, 1000);
            }

            load();
        })();
    </script>
@endpush
