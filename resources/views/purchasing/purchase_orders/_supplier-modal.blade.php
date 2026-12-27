{{-- Blade adapter of the Design System CRUD modal, using Bootstrap's focus trap and dismissal. --}}
@push('head')
    <link rel="stylesheet" href="{{ asset('css/po-supplier-create.css') }}">
@endpush

{{-- Keep this form outside the PO form so Enter and validation only submit the supplier. --}}
@push('modals')
    <div class="modal fade po-supplier-modal" id="po-supplier-modal" tabindex="-1"
        aria-labelledby="po-supplier-modal-title" aria-describedby="po-supplier-modal-description" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form id="po-supplier-create-form" class="modal-content" method="POST"
                action="{{ route('master.suppliers.quick_store') }}" novalidate>
                @csrf
                <div class="modal-header">
                    <div>
                        <h2 class="modal-title" id="po-supplier-modal-title">Tambah supplier</h2>
                        <p id="po-supplier-modal-description">Simpan supplier baru dan langsung gunakan di PO ini.</p>
                    </div>
                    <x-gf.button variant="ghost" class="po-supplier-close" data-bs-dismiss="modal" aria-label="Tutup form supplier">
                        <i class="bi bi-x-lg" aria-hidden="true"></i>
                    </x-gf.button>
                </div>
                <div class="modal-body">
                    <div id="po-supplier-create-error" class="alert alert-danger" role="alert" tabindex="-1" hidden></div>
                    <div class="po-supplier-modal-grid">
                        <div class="gf-field">
                            <label for="po-new-supplier-code">Kode supplier <span aria-hidden="true">*</span></label>
                            <input id="po-new-supplier-code" class="form-control" name="code" required maxlength="50"
                                placeholder="Contoh: SUP001" autocomplete="off" spellcheck="false"
                                aria-describedby="po-new-supplier-code-error">
                            <div id="po-new-supplier-code-error" class="invalid-feedback"></div>
                        </div>
                        <div class="gf-field">
                            <label for="po-new-supplier-name">Nama supplier <span aria-hidden="true">*</span></label>
                            <input id="po-new-supplier-name" class="form-control" name="name" required maxlength="255"
                                placeholder="Nama usaha atau supplier" autocomplete="organization"
                                aria-describedby="po-new-supplier-name-error">
                            <div id="po-new-supplier-name-error" class="invalid-feedback"></div>
                        </div>
                        <div class="po-supplier-optional">Kontak <span>Opsional</span></div>
                        <div class="gf-field">
                            <label for="po-new-supplier-phone">Telepon / WhatsApp</label>
                            <input id="po-new-supplier-phone" class="form-control" type="tel" name="phone" maxlength="50"
                                placeholder="08xxxxxxxxxx" autocomplete="tel"
                                aria-describedby="po-new-supplier-phone-error">
                            <div id="po-new-supplier-phone-error" class="invalid-feedback"></div>
                        </div>
                        <div class="gf-field">
                            <label for="po-new-supplier-email">Email</label>
                            <input id="po-new-supplier-email" class="form-control" type="email" name="email" maxlength="255"
                                placeholder="nama@usaha.com" autocomplete="email"
                                aria-describedby="po-new-supplier-email-error">
                            <div id="po-new-supplier-email-error" class="invalid-feedback"></div>
                        </div>
                        <div class="gf-field po-supplier-field-full">
                            <label for="po-new-supplier-address">Alamat</label>
                            <textarea id="po-new-supplier-address" class="form-control" name="address" rows="2"
                                placeholder="Alamat supplier" autocomplete="street-address"
                                aria-describedby="po-new-supplier-address-error"></textarea>
                            <div id="po-new-supplier-address-error" class="invalid-feedback"></div>
                        </div>
                    </div>
                    <p class="po-supplier-modal-note"><i class="bi bi-info-circle" aria-hidden="true"></i>
                        Supplier disimpan sebagai aktif untuk semua jenis pembelian.</p>
                </div>
                <div class="modal-footer">
                    <span id="po-supplier-save-status" role="status" aria-live="polite"></span>
                    <x-gf.button variant="ghost" data-bs-dismiss="modal">Batal</x-gf.button>
                    <x-gf.button type="submit" id="po-supplier-save">
                        <i class="bi bi-check2" aria-hidden="true"></i> Simpan &amp; pilih
                    </x-gf.button>
                </div>
            </form>
        </div>
    </div>
@endpush

@push('scripts')
    <script src="{{ asset('js/po-supplier-create.js') }}" defer></script>
@endpush
