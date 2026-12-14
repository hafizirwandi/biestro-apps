<script>
    const addWahana = document.getElementById('addWahana');
    const listWahana = document.getElementById("listWahana");
    const btnSubmit = document.getElementById("btnSubmit");
    const ruleType = document.getElementById('ruleType');
    const selectedWahanas = @json($selectedWahanas ?? []);

    // Tampilkan field sesuai jenis promo. Fieldset disabled → input di dalamnya
    // tidak divalidasi browser dan tidak ikut terkirim.
    function toggleRuleType() {
        const isBuyGet = ruleType.value === 'buy_get';
        [['minPurchaseFields', !isBuyGet], ['wahanaSection', !isBuyGet], ['buyGetFields', isBuyGet], ['productSection', isBuyGet]]
            .forEach(([id, show]) => {
                const el = document.getElementById(id);
                el.disabled = !show;
                el.style.display = show ? '' : 'none';
            });
    }
    ruleType.addEventListener('change', toggleRuleType);
    toggleRuleType();

    function renderWahanaRowsFromEdit() {
        if (!Array.isArray(selectedWahanas)) return;

        selectedWahanas.forEach(item => {
            const row = createWahanaRow();
            row.querySelector('select[name="wahana_id[]"]').value = item.wahana_id;
            row.querySelector('input[name="qty[]"]').value = item.qty;
            listWahana.appendChild(row);
        });
    }

    const wahanaList = [];
    async function loadWahanaData() {
        try {
            const response = await fetch("{{ route('wahana.get-data') }}");
            const data = await response.json();
            wahanaList.push(...data.data);
            renderWahanaRowsFromEdit();
        } catch (error) {
            console.error("Gagal ambil data wahana:", error);
        }
    }

    // Fungsi untuk membuat 1 baris input wahana + qty + tombol hapus
    function createWahanaRow() {
        const div = document.createElement("div");
        div.className = "d-flex gap-2 p-0 mb-3 align-items-center list-wahana";

        const select = document.createElement("select");
        select.required = true;
        select.name = "wahana_id[]";
        select.className = "form-select";

        const defaultOption = document.createElement("option");
        defaultOption.value = "";
        defaultOption.textContent = "Choose Wahana";
        select.appendChild(defaultOption);

        wahanaList.forEach(wahana => {
            const option = document.createElement("option");
            option.value = wahana.id;
            option.textContent = wahana.name;
            select.appendChild(option);
        });

        const inputQty = document.createElement("input");
        inputQty.type = "number";
        inputQty.name = "qty[]";
        inputQty.className = "form-control";
        inputQty.style.width = "70px";
        inputQty.value = 1;

        const btnDelete = document.createElement("a");
        btnDelete.href = "javascript:;";
        btnDelete.className = "btn btn-danger btn-remove-wahana";
        btnDelete.innerHTML = `<i class="ti ti-trash ti-sm"></i>`;
        btnDelete.addEventListener('click', function(e) {
            e.target.closest(".list-wahana").remove();
        });

        div.appendChild(select);
        div.appendChild(inputQty);
        div.appendChild(btnDelete);

        return div;
    }

    addWahana.addEventListener("click", function(e) {
        e.preventDefault();
        listWahana.appendChild(createWahanaRow());
    })

    btnSubmit.addEventListener("click", function(e) {
        // Beli X gratis Y tidak pakai daftar wahana
        if (ruleType.value === 'buy_get') return;

        const wahanaSelects = document.querySelectorAll('select[name="wahana_id[]"]');
        const qtyInputs = document.querySelectorAll('input[name="qty[]"]');

        let isValid = true;
        let selectedValues = new Set();

        if (wahanaSelects.length === 0) {
            alert("Pilih wahana terlebih dahulu");
            isValid = false;
        }

        for (let i = 0; i < wahanaSelects.length; i++) {
            const selectedValue = wahanaSelects[i].value;
            const qtyValue = qtyInputs[i]?.value;

            if (!selectedValue || !qtyValue || qtyValue <= 0) {
                alert("Pastikan semua wahana dan quantity telah diisi dengan benar.");
                isValid = false;
                break;
            }

            if (selectedValues.has(selectedValue)) {
                alert("Terdapat wahana yang dipilih lebih dari sekali. Harap pilih berbeda.");
                isValid = false;
                break;
            }

            selectedValues.add(selectedValue);
        }

        if (!isValid) {
            e.preventDefault(); // cegah submit form
        }
    })

    loadWahanaData();
</script>
