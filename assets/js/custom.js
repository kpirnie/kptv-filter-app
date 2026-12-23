const csrfToken = document
  .querySelector('meta[name="csrf-token"]')
  ?.getAttribute("content");

// intercept XHR
if (typeof XMLHttpRequest !== "undefined" && csrfToken) {
  const _open = XMLHttpRequest.prototype.open;
  XMLHttpRequest.prototype.open = function (...args) {
    this._method = args[0];
    return _open.apply(this, args);
  };
  const _send = XMLHttpRequest.prototype.send;
  XMLHttpRequest.prototype.send = function (...args) {
    if (this._method?.toUpperCase() === "POST") {
      this.setRequestHeader("X-CSRF-TOKEN", csrfToken);
      this.setRequestHeader("X-Requested-With", "XMLHttpRequest");
    }
    return _send.apply(this, args);
  };
}

// intercept fetch
if (typeof window.fetch !== "undefined" && csrfToken) {
  const _fetch = window.fetch;
  window.fetch = function (input, init = {}) {
    const method = (init.method || "GET").toUpperCase();
    if (method === "POST") {
      init.headers = new Headers(init.headers);
      init.headers.set("X-Requested-With", "XMLHttpRequest");
      if (!init.headers.has("X-KPT-DataTables-Token")) {
        if (!init.headers.has("X-CSRF-TOKEN")) {
          init.headers.set("X-CSRF-TOKEN", csrfToken);
        }
        if (init.body instanceof FormData) {
          init.body.append("csrf", csrfToken);
        }
      }
    }
    return _fetch.call(this, input, init);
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
