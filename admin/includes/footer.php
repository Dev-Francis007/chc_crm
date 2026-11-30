    <footer class="page-footer">
        &copy; <?= date('Y') ?> Consumer Healthcare Compliance Workspace <span aria-hidden="true">•</span> Admin Portal
    </footer>
    </div>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/fixedheader/3.4.0/js/dataTables.fixedHeader.min.js"></script>
    <script src="https://cdn.datatables.net/keytable/2.11.2/js/dataTables.keyTable.min.js"></script>
    <script>
        $(function() {
            let activeFilterMenu = null;
            const selectedFilters = new Map();
            $.fn.dataTable.ext.search.push(function(settings, searchData, dataIndex) {
                let matches = true;
                selectedFilters.forEach(function(values, filterKey) {
                    const separator = filterKey.lastIndexOf(':');
                    const tableId = filterKey.slice(0, separator);
                    if (settings.nTable.id !== tableId) return;
                    const columnIndex = Number(filterKey.slice(separator + 1));
                    const row = settings.aoData[dataIndex];
                    const cell = row && row.anCells ? row.anCells[columnIndex] : null;
                    if (!cell || !values.has(filterCellValue(cell))) matches = false;
                });
                return matches;
            });

            function closeFilterMenu() {
                if (activeFilterMenu) {
                    activeFilterMenu.remove();
                    activeFilterMenu = null;
                }
                $('.admin-filter-trigger[aria-expanded="true"]').attr('aria-expanded', 'false');
            }

            function filterCellValue(cell) {
                const summary = cell.querySelector('.posted-failed-summary');
                if (summary) return summary.innerText.trim() || '(Blanks)';
                const select = cell.querySelector('select');
                if (select) return select.options[select.selectedIndex]?.text.trim() || '(Blanks)';
                const button = cell.querySelector('button');
                if (button) return button.textContent.trim() || '(Blanks)';
                return (cell.innerText || cell.textContent).trim() || '(Blanks)';
            }

            $('.datatable').each(function(tableIndex) {
                const table = this;
                if (!table.id) table.id = `admin-datatable-${tableIndex}`;
                if ($.fn.dataTable.isDataTable(table)) return;

                $(table).DataTable({
                    fixedHeader: {
                        header: true,
                        headerOffset: document.getElementById('master-top-nav')?.offsetHeight || 0
                    },
                    orderCellsTop: true,
                    order: [],
                    keys: true,
                    searching: true,
                    dom: 't<"dataTables_info"i><"dataTables_pagination"p>',
                    language: {
                        emptyTable: table.dataset.emptyMessage || 'No records available.',
                        zeroRecords: 'No matching records found.'
                    },
                    initComplete: function() {
                        const api = this.api();
                        const searchWrap = document.createElement('label');
                        searchWrap.className = 'admin-grid-search';
                        const searchInput = document.createElement('input');
                        searchInput.type = 'search';
                        searchInput.placeholder = 'Search this table...';
                        searchInput.setAttribute('aria-label', 'Search this table');
                        searchWrap.appendChild(searchInput);
                        const tableWrapper = table.parentElement;
                        const wrapper = table.closest('.table-wrap, .card') || tableWrapper;
                        wrapper.insertBefore(searchWrap, tableWrapper);
                        $(searchInput).on('keyup input', function() {
                            api.search(this.value).draw();
                        });

                        api.columns().every(function(columnIndex) {
                            const header = this.header();
                            const title = header.textContent.trim();
                            const button = document.createElement('button');
                            button.type = 'button';
                            button.className = 'admin-filter-trigger';
                            button.dataset.tableId = table.id;
                            button.dataset.columnIndex = columnIndex;
                            button.setAttribute('aria-label', `Filter ${title}`);
                            button.setAttribute('aria-expanded', 'false');
                            button.title = `Filter ${title}`;
                            button.innerHTML = '<i class="fas fa-filter" aria-hidden="true"></i>';
                            header.appendChild(button);
                        });
                    }
                });
            });

            $(document).on('click', '.admin-filter-trigger', function(event) {
                event.preventDefault();
                event.stopPropagation();

                const trigger = this;
                const table = document.getElementById(trigger.dataset.tableId);
                if (!table || !$.fn.dataTable.isDataTable(table)) return;
                const columnIndex = Number(trigger.dataset.columnIndex);
                const filterKey = `${table.id}:${columnIndex}`;
                if (activeFilterMenu && activeFilterMenu.dataset.filterKey === filterKey) {
                    closeFilterMenu();
                    return;
                }
                closeFilterMenu();

                const column = $(table).DataTable().column(columnIndex);
                const values = new Set();
                column.nodes().each(function(cell) {
                    values.add(filterCellValue(cell));
                });

                const menu = document.createElement('div');
                menu.className = 'admin-filter-menu';
                menu.dataset.filterKey = filterKey;
                const search = document.createElement('input');
                search.type = 'search';
                search.className = 'admin-filter-search';
                search.placeholder = 'Search values...';
                search.setAttribute('aria-label', `Search values in ${trigger.title.replace(/^Filter /, '')}`);
                const options = document.createElement('div');
                options.className = 'admin-filter-options';
                const chosen = selectedFilters.get(filterKey) || values;

                values.forEach(function(value) {
                    const label = document.createElement('label');
                    label.className = 'admin-filter-option';
                    const checkbox = document.createElement('input');
                    checkbox.type = 'checkbox';
                    checkbox.value = value;
                    checkbox.checked = chosen.has(value);
                    const text = document.createElement('span');
                    text.textContent = value;
                    label.append(checkbox, text);
                    options.appendChild(label);
                });

                const clear = document.createElement('button');
                clear.type = 'button';
                clear.className = 'admin-filter-clear';
                clear.textContent = 'Clear';
                const apply = document.createElement('button');
                apply.type = 'button';
                apply.className = 'admin-filter-apply';
                apply.textContent = 'Apply';
                const actions = document.createElement('div');
                actions.className = 'admin-filter-actions';
                actions.append(apply, clear);
                menu.append(search, options, actions);
                document.body.appendChild(menu);
                activeFilterMenu = menu;
                trigger.setAttribute('aria-expanded', 'true');

                const bounds = trigger.getBoundingClientRect();
                const left = Math.max(8, Math.min(bounds.left, window.innerWidth - 268));
                const top = Math.max(8, Math.min(bounds.bottom + 4, window.innerHeight - 368));
                menu.style.left = `${left}px`;
                menu.style.top = `${top}px`;

                const applyFilter = function() {
                    const selectedValues = Array.from(options.querySelectorAll('input:checked')).map((input) => input.value);
                    selectedFilters.set(filterKey, new Set(selectedValues));
                    column.draw();
                };
                apply.addEventListener('click', applyFilter);
                search.addEventListener('input', function() {
                    const query = search.value.trim().toLocaleLowerCase();
                    options.querySelectorAll('.admin-filter-option').forEach((label) => {
                        label.hidden = !label.textContent.toLocaleLowerCase().includes(query);
                    });
                });
                clear.addEventListener('click', function() {
                    options.querySelectorAll('input').forEach((input) => {
                        input.checked = true;
                    });
                    selectedFilters.delete(filterKey);
                    column.search('').draw();
                });
            });

            $('.datatable').on('key.dt', function(event, datatable, key, cell, originalEvent) {
                if (!cell || !originalEvent || !/^[\x20-\x7e]$/.test(originalEvent.key)) return;
                const editor = cell.node().querySelector('select, input, textarea');
                if (editor) editor.focus();
            });

            $(document).on('click', function(event) {
                if (!event.target.closest('.admin-filter-menu, .admin-filter-trigger')) closeFilterMenu();
            });
            $(window).on('resize scroll', closeFilterMenu);
        });
    </script>
    <?php
    require_once __DIR__ . '/../../shared/global_tracking.php';
    ?>
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        document.addEventListener('dblclick', function(e) {
            const phoneElement = e.target.closest('.click-to-call');
            if (phoneElement) {
                const phoneNumber = phoneElement.getAttribute('data-phone');
                if (phoneNumber) {
                    window.location.href = 'tel:' + phoneNumber.replace(/[^\d+]/g, '');
                }
            }
        });
    });
    </script>
    </body>

    </html>