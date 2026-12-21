 <script>
     // Semua cetak (tiket/struk/rekap shift) lewat Print Bridge di komputer kasir.
     window.PRINT_MODE = 'bridge';
     window.PRINT_BRIDGE_URL = @json(setting('print_bridge_url') ?: 'http://127.0.0.1:9100');

     // ── CSRF guard ─────────────────────────────────────────────────────
     // Halaman kasir sering terbuka berjam-jam. Saat session habis, token CSRF
     // di halaman jadi basi → "CSRF token mismatch" waktu Pay/Simpan.
     // 1) Token diperbarui berkala (sekaligus menjaga session tetap hidup).
     // 2) Setiap POST/PUT/DELETE ke server ini selalu memakai token terbaru,
     //    dan jika tetap 419, token diambil ulang lalu request diulang sekali
     //    (aman: request 419 ditolak sebelum diproses, tidak ada data dobel).
     (function() {
         let token = @json(csrf_token());
         const tokenUrl = @json(route('csrf-token'));
         const nativeFetch = window.fetch.bind(window);

         function applyToken(t) {
             token = t;
             window.CSRF_TOKEN = t;
             document.querySelectorAll('meta[name="csrf-token"]').forEach(m => m.setAttribute('content', t));
             document.querySelectorAll('input[name="_token"]').forEach(i => i.value = t);
         }

         async function refreshCsrfToken() {
             const res = await nativeFetch(tokenUrl, {
                 credentials: 'same-origin',
                 cache: 'no-store',
                 headers: { 'Accept': 'application/json' }
             });
             if (!res.ok) throw new Error('Gagal memperbarui token (' + res.status + ')');
             const data = await res.json();
             applyToken(data.token);
             return data.token;
         }
         window.refreshCsrfToken = refreshCsrfToken;
         window.getCsrfToken = () => token;

         function isSameOrigin(input) {
             try {
                 const url = new URL(typeof input === 'string' ? input : input.url, location.href);
                 return url.origin === location.origin;
             } catch (_) {
                 return false;
             }
         }

         function withFreshToken(input, init) {
             const headers = new Headers(init.headers || (input instanceof Request ? input.headers : undefined));
             headers.set('X-CSRF-TOKEN', token);
             let body = init.body;
             // Laravel memprioritaskan _token di body daripada header → ganti juga
             if (body instanceof FormData || body instanceof URLSearchParams) {
                 if (body.has('_token')) body.set('_token', token);
             } else if (typeof body === 'string' && body.indexOf('"_token"') !== -1) {
                 try {
                     const json = JSON.parse(body);
                     if (json && typeof json === 'object' && '_token' in json) {
                         json._token = token;
                         body = JSON.stringify(json);
                     }
                 } catch (_) {}
             }
             return Object.assign({}, init, { headers, body });
         }

         window.fetch = async function(input, init) {
             init = init || {};
             const method = String(init.method || (input instanceof Request ? input.method : 'GET')).toUpperCase();
             if (['GET', 'HEAD', 'OPTIONS'].includes(method) || !isSameOrigin(input)) {
                 return nativeFetch(input, init);
             }
             let res = await nativeFetch(input, withFreshToken(input, init));
             if (res.status === 419) {
                 try {
                     await refreshCsrfToken();
                     res = await nativeFetch(input, withFreshToken(input, init));
                 } catch (_) {}
             }
             return res;
         };

         // Form biasa (non-AJAX): pastikan _token terbaru sebelum submit
         document.addEventListener('submit', e => {
             const input = e.target.querySelector && e.target.querySelector('input[name="_token"]');
             if (input) input.value = token;
         }, true);

         setInterval(() => refreshCsrfToken().catch(() => {}), 10 * 60 * 1000);
         document.addEventListener('visibilitychange', () => {
             if (document.visibilityState === 'visible') refreshCsrfToken().catch(() => {});
         });
     })();
 </script>

 <!-- Core JS -->
 <!-- build:js assets/vendor/js/core.js -->

 <script src="{{ asset('vuexy/assets/vendor/libs/jquery/jquery.js') }}"></script>
 <script src="https://cdn.jsdelivr.net/npm/autonumeric@4.5.4/dist/autoNumeric.min.js"></script>
 <script src="{{ asset('vuexy/assets/vendor/libs/popper/popper.js') }}"></script>
 <script src="{{ asset('vuexy/assets/vendor/js/bootstrap.js') }}"></script>
 <script src="{{ asset('vuexy/assets/vendor/libs/node-waves/node-waves.js') }}"></script>
 <script src="{{ asset('vuexy/assets/vendor/libs/perfect-scrollbar/perfect-scrollbar.js') }}"></script>
 <script src="{{ asset('vuexy/assets/vendor/libs/hammer/hammer.js') }}"></script>

 <script src="{{ asset('vuexy/assets/vendor/js/menu.js') }}"></script>

 <!-- endbuild -->

 <!-- Vendors JS -->
 <script src="{{ asset('vuexy/assets/vendor/libs/datatables-bs5/datatables-bootstrap5.js') }}"></script>
 <script src="{{ asset('vuexy/assets/vendor/libs/sweetalert2/sweetalert2.js') }}"></script>
 <script src="{{ asset('vuexy/assets/vendor/libs/select2/select2.js') }}"></script>

 <!-- Main JS -->
 <script src="{{ asset('vuexy/assets/js/main.js') }}"></script>
 <script src="{{ asset('vuexy/assets/js/forms-selects.js') }}"></script>
 <script src="{{ asset('vuexy') }}/assets/vendor/libs/moment/moment.js"></script>
 <script src="{{ asset('vuexy') }}/assets/vendor/libs/bootstrap-datepicker/bootstrap-datepicker.js"></script>
 <script src="{{ asset('vuexy') }}/assets/vendor/libs/bootstrap-daterangepicker/bootstrap-daterangepicker.js"></script>

 <script>
     var bsRangePickerBasic = $('#bs-rangepicker-basic');
     if (bsRangePickerBasic.length) {
         bsRangePickerBasic.daterangepicker({
             opens: isRtl ? 'left' : 'right'
         });
     }
 </script>

 <script>
     $(document).ready(function() {
         $('.auto-numeric').each(function() {
             if (!AutoNumeric.getAutoNumericElement(this)) {
                 new AutoNumeric(this, {
                     digitGroupSeparator: ',',
                     decimalPlaces: 0,
                     currencySymbol: 'Rp. ',
                     unformatOnSubmit: true
                 });
             }
         });
         $('#myModal').on('shown.bs.modal', function() {
             $('.auto-numeric').each(function() {
                 if (!AutoNumeric.getAutoNumericElement(this)) {
                     new AutoNumeric(this, {
                         digitGroupSeparator: ',',
                         decimalPlaces: 0,
                         currencySymbol: 'Rp. ',
                         unformatOnSubmit: true
                     });
                 }
             });
         });
         $(".select2").select2();
         $(".datatable").DataTable({

             dom: '<<"dt-action-buttons text-end pt-3 pt-md-0"B>><"row"<"col-sm-12 col-md-6"l><"col-sm-12 col-md-6 d-flex justify-content-center justify-content-md-end"f>>t<"row"<"col-sm-12 col-md-6"i><"col-sm-12 col-md-6"p>>',

             buttons: [{
                     extend: 'collection',
                     className: 'btn btn-label-primary dropdown-toggle me-2 waves-effect waves-light',
                     text: '<i class="ti ti-file-export me-sm-1"></i> <span class="d-none d-sm-inline-block">Export</span>',
                     buttons: [{
                             extend: 'print',
                             text: '<i class="ti ti-printer me-1" ></i>Print',
                             className: 'dropdown-item',


                         },
                         {
                             extend: 'csv',
                             text: '<i class="ti ti-file-text me-1" ></i>Csv',
                             className: 'dropdown-item',

                         },
                         {
                             extend: 'excel',
                             text: '<i class="ti ti-file-spreadsheet me-1"></i>Excel',
                             className: 'dropdown-item',

                         },
                         {
                             extend: 'pdf',
                             text: '<i class="ti ti-file-description me-1"></i>Pdf',
                             className: 'dropdown-item',

                         },
                         {
                             extend: 'copy',
                             text: '<i class="ti ti-copy me-1" ></i>Copy',
                             className: 'dropdown-item',

                         }
                     ]
                 }

             ]
         });
     });
 </script>

 @if (session('success'))
     <script>
         Swal.fire({
             icon: 'success',
             title: 'Success!',
             text: '{{ session('success') }}',
             customClass: {
                 confirmButton: 'btn btn-primary waves-effect waves-light'
             },
             buttonsStyling: false
         });
     </script>
 @endif
 @if (session('error'))
     <script>
         Swal.fire({
             icon: 'error',
             title: 'Fail!',
             text: '{{ session('error') }}',
             customClass: {
                 confirmButton: 'btn btn-primary waves-effect waves-light'
             },
             buttonsStyling: false
         });
     </script>
 @endif
 @hasSection('script')
     @yield('script')
 @endif
 <!-- Page JS -->
