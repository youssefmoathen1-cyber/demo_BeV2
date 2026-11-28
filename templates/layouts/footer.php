    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= asset('js/app.js') ?>"></script>
<script>
// Auto-generate data-label from table headers for mobile card view
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.table').forEach(function(table) {
        var headers = [];
        var thead = table.querySelector('thead');
        if (!thead) return;
        thead.querySelectorAll('th').forEach(function(th) {
            headers.push(th.textContent.trim());
        });
        table.querySelectorAll('tbody tr').forEach(function(row) {
            row.querySelectorAll('td').forEach(function(td, idx) {
                if (headers[idx]) {
                    td.setAttribute('data-label', headers[idx]);
                }
            });
        });
    });
});
</script>
</body>
</html>
