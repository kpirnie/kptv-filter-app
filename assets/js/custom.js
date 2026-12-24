const csrfToken = document
  .querySelector('meta[name="csrf-token"]')
  ?.getAttribute("content");

// Keep form tokens on same-origin requests. DataTables supplies its own token.
if (typeof window.fetch !== "undefined" && csrfToken) {
  const fetchRequest = window.fetch;
  window.fetch = function (input, init) {
    const request = input instanceof Request ? input : null;
    const method = (init?.method ?? request?.method ?? "GET").toUpperCase();
    if (method !== "POST") {
      return fetchRequest.call(this, input, init);
    }

    const url = new URL(request?.url ?? input, document.baseURI);
    if (url.origin !== window.location.origin) {
      return fetchRequest.call(this, input, init);
    }

    const headers = new Headers(init?.headers ?? request?.headers);
    headers.set("X-Requested-With", "XMLHttpRequest");
    if (!headers.has("X-KPT-DataTables-Token") && !headers.has("X-CSRF-TOKEN")) {
      headers.set("X-CSRF-TOKEN", csrfToken);
    }

    return fetchRequest.call(this, input, { ...init, headers });
  };
}

// clear bulk selections when the stream list redraws
document.addEventListener("DOMContentLoaded", () => {
  const table = window.DataTables;
  if (table?.tableName !== "kptv_streams s") {
    return;
  }

  const renderTable = table.renderTable.bind(table);
  table.renderTable = (rows) => {
    table.selectedIds.clear();
    document.querySelectorAll(".datatables-select-all").forEach((checkbox) => {
      checkbox.checked = false;
    });
    table.updateBulkActionButtons();
    return renderTable(rows);
  };
});
