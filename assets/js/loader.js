// @ts-check
// Try on Kiroid: the loader stores include (served at kiroid.com/embed/loader.js,
// plan D7). Plain JavaScript, no build step, no dependencies. The WooCommerce
// plugin and the Shopify app each ship a copy: after changing this file, run
// `pnpm loader:sync` (plan D22).
//
// The store plugin renders each "Try on Kiroid" button hidden and puts its
// config before this script:
//   WooCommerce: window.kiroidTryOn = { merchantId, productId, kiroidUrl, storeApi, cartUrl, version }
//   Shopify:     window.kiroidTryOn = { platform: "shopify", merchantId, productId, kiroidUrl, cartUrl,
//                                      root, products: { <productId>: <handle> }, currency, version }
//   A custom site (docs/plugins/custom/PLAN.md, C5-C8; the guide at
//   kiroid.com/developers/custom-site) loads this file from kiroid.com itself,
//   so what it accepts is a contract with live sites: only add to it.
//                window.kiroidTryOn = { platform: "custom", merchantId, kiroidUrl, cartUrl, currency?,
//                                       addToCart(items), getStoreData?(productIds), getVariant?(button), version }
//   or window.Kiroid.init(config) when the config comes later (single-page
//   apps); window.Kiroid.refresh() after a route change; window.Kiroid.open().
//   Its buttons show only for products Kiroid has mapped (asked of
//   /api/merchants/<id>/products), and buttons added later are found too.
// This shows the buttons once WebGPU gives an adapter (D8). A click opens a
// modal with Kiroid's room in an iframe (kiroid.com/embed/room?m=&p=&v=), and
// answers the room's messages (docs/plugins/woocommerce/PLAN.md, "Message
// protocol"): stock and prices from the store's own API (WooCommerce's Store
// API, Shopify's /products/<handle>.js), adding to the store's cart (D5), size-picked as a DOM event, close. It accepts messages
// only from Kiroid's origin and the room's window. It sets no cookies and
// sends Kiroid nothing about the shopper; only its own errors (D20).
(function () {
  "use strict";

  /** @typedef {{ code: string, minorUnit: number, prefix: string, suffix: string }} StoreCurrency */
  /** @typedef {{ variantId: string, quantity: number }} CartItem */
  /** @typedef {{ platform?: "woocommerce" | "shopify" | "custom", merchantId: string, productId?: string, kiroidUrl: string, storeApi?: string, cartUrl: string, root?: string, products?: Record<string, string>, currency?: StoreCurrency, version?: string, addToCart?: (items: CartItem[]) => Promise<{ ok: boolean, error?: string }>, getStoreData?: (productIds: string[]) => Promise<Record<string, any>>, getVariant?: (button: HTMLElement) => string | undefined }} Config */
  /** @typedef {{ inStock: boolean, price: string }} StoreVariation */
  /** @typedef {{ variations: Record<string, StoreVariation>, currency: StoreCurrency }} StoreProduct */
  /** @typedef {{ init(config: Config): void, refresh(): Promise<void>, open(target: { productId: string, variantId?: string }): void }} KiroidApi */

  const w = /** @type {Window & { kiroidTryOn?: Config, __kiroidTryOn?: boolean, jQuery?: any, Kiroid?: KiroidApi }} */ (window);
  // a second copy on the page hands its config to the first
  if (w.__kiroidTryOn) {
    if (w.kiroidTryOn && w.Kiroid) w.Kiroid.init(w.kiroidTryOn);
    return;
  }
  w.__kiroidTryOn = true;

  const PROTOCOL = 1;
  const READY_TIMEOUT_MS = 20000;
  const ID = /^[A-Za-z0-9_-]{1,64}$/;
  /** @type {Config} */
  let config = /** @type {any} */ (null);
  /** @type {string} */
  let kiroid = "";
  // Where the room really is: kiroid, or its www. twin when Kiroid redirects
  // there (kiroid.com → www.kiroid.com). Learnt from the room's own messages,
  // which must also come from the iframe this loader made.
  /** @type {string} */
  let roomOrigin = "";

  /** @param {string} origin */
  function isKiroid(origin) {
    if (origin === kiroid) return true;
    try {
      const k = new URL(kiroid);
      const twin = k.host.startsWith("www.") ? k.host.slice(4) : "www." + k.host;
      return origin === k.protocol + "//" + twin;
    } catch {
      return false;
    }
  }

  // ---- errors, to Kiroid (D20): where and a short message, nothing else ----

  /** @param {unknown} error */
  function report(error) {
    if (!kiroid) return;
    try {
      const message = String(error instanceof Error ? error.message : error).slice(0, 300);
      const body = JSON.stringify({ merchantId: config && config.merchantId, type: "error", where: "loader", message });
      if (navigator.sendBeacon) navigator.sendBeacon(kiroid + "/api/embed/events", body);
    } catch {
      // never in the store's way
    }
  }

  // ---- WooCommerce's Store API ----

  // A Store API address, from rest_url('wc/store/v1/') with pretty permalinks
  // (…/wp-json/wc/store/v1/) or without (…/?rest_route=/wc/store/v1/)
  /** @param {string} route @param {Record<string, string | string[]>} [params] */
  function api(route, params) {
    const url = new URL(config.storeApi || "", location.href);
    const plain = url.searchParams.get("rest_route");
    if (plain !== null) url.searchParams.set("rest_route", plain.replace(/\/?$/, "/") + route);
    else url.pathname = url.pathname.replace(/\/?$/, "/") + route;
    for (const [key, value] of Object.entries(params || {})) {
      for (const v of Array.isArray(value) ? value : [value]) url.searchParams.append(key, v);
    }
    return url.toString();
  }
  // The route as the batch endpoint wants it: /wc/store/v1/<route>
  /** @param {string} route */
  function routePath(route) {
    const url = new URL(config.storeApi || "", location.href);
    const plain = url.searchParams.get("rest_route");
    const base = plain !== null ? plain : url.pathname.replace(/^.*?\/wp-json/, "");
    return base.replace(/\/?$/, "/") + route;
  }

  /** @param {string} url */
  async function getJson(url) {
    const res = await fetch(url, { credentials: "same-origin", headers: { Accept: "application/json" } });
    if (!res.ok) throw new Error("Store " + res.status);
    return { body: await res.json(), res };
  }

  /** @param {any} prices @returns {StoreCurrency} */
  function currencyOf(prices) {
    return {
      code: String((prices && prices.currency_code) || ""),
      minorUnit: Number((prices && prices.currency_minor_unit) ?? 2),
      prefix: String((prices && prices.currency_prefix) || ""),
      suffix: String((prices && prices.currency_suffix) || ""),
    };
  }

  // Stock and price of every variation of these products (and of simple
  // ones, which are their own one variation), in as few requests as the
  // Store API allows (100 a page)
  /** @param {string[]} ids @returns {Promise<Record<string, StoreProduct>>} */
  async function wooStoreData(ids) {
    /** @type {Record<string, StoreProduct>} */
    const out = {};
    const list = ids.filter((id) => /^\d+$/.test(id)).slice(0, 100);
    if (!list.length) return out;
    const parents = (await getJson(api("products", { "include[]": list, per_page: "100" }))).body;
    for (const p of parents) {
      const entry = { variations: /** @type {Record<string, StoreVariation>} */ ({}), currency: currencyOf(p.prices) };
      if (p.type !== "variable") entry.variations[String(p.id)] = { inStock: !!p.is_in_stock, price: String(p.prices && p.prices.price) };
      out[String(p.id)] = entry;
    }
    const variable = parents.filter((/** @type {any} */ p) => p.type === "variable").map((/** @type {any} */ p) => String(p.id));
    for (let page = 1, pages = 1; variable.length && page <= pages && page <= 10; page++) {
      const { body, res } = await getJson(api("products", { type: "variation", "parent[]": variable, per_page: "100", page: String(page) }));
      pages = Number(res.headers.get("X-WP-TotalPages") || 1);
      for (const v of body) {
        const parent = out[String(v.parent)];
        if (parent) parent.variations[String(v.id)] = { inStock: !!v.is_in_stock, price: String(v.prices && v.prices.price) };
      }
    }
    return out;
  }

  // The store's words, without its HTML entities ("&quot;")
  /** @param {string} html */
  function text(html) {
    return new DOMParser().parseFromString(html, "text/html").documentElement.textContent || "";
  }

  // Adding to the cart (D5): a fresh nonce from GET cart (page caches serve
  // stale ones), then one batch request for every item, then the theme's
  // mini carts are told
  /** @param {{ variantId: string, quantity: number }[]} items */
  async function wooAddToCart(items) {
    const { res } = await getJson(api("cart"));
    const nonce = res.headers.get("Nonce") || res.headers.get("X-WC-Store-API-Nonce") || "";
    const batch = await fetch(api("batch"), {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({
        requests: items.slice(0, 10).map((i) => ({
          method: "POST",
          path: routePath("cart/add-item"),
          headers: { Nonce: nonce },
          body: { id: Number(i.variantId), quantity: Math.max(1, Math.min(10, Number(i.quantity) || 1)) },
        })),
      }),
    });
    const body = await batch.json().catch(() => null);
    const responses = (body && body.responses) || [];
    const failed = responses.find((/** @type {any} */ r) => r.status >= 300);
    if (!batch.ok || !responses.length || failed) {
      const message = failed && failed.body && failed.body.message;
      throw new Error(message ? text(message) : "The store couldn't add it to the cart.");
    }
    if (w.jQuery) w.jQuery(document.body).trigger("wc_fragment_refresh");
    document.body.dispatchEvent(new CustomEvent("wc-blocks_added_to_cart", { bubbles: true, cancelable: true, detail: { preserveCartData: false } }));
  }

  // The variation the theme's form has chosen, if any
  /** @param {HTMLElement} button */
  function wooChosenVariation(button) {
    const scope = button.closest("form, .product, .wp-block-woocommerce-product-template, .wp-block-group") || document;
    const input = /** @type {HTMLInputElement | null} */ (scope.querySelector('input[name="variation_id"]') || document.querySelector('input[name="variation_id"]'));
    return input && /^\d+$/.test(input.value) && input.value !== "0" ? input.value : "";
  }

  // ---- Shopify's storefront (Ajax API) ----

  // A storefront address under the market's root (routes.root_url: "/" or "/en-gb")
  /** @param {string} route */
  function shopifyUrl(route) {
    const url = new URL(config.root || "/", location.href);
    url.pathname = url.pathname.replace(/\/?$/, "/") + route;
    url.search = "";
    return url.toString();
  }

  // Shopify's prices are always in hundredths, whatever the currency
  /** @returns {StoreCurrency} */
  function shopifyCurrency() {
    const c = config.currency;
    return { code: String((c && c.code) || ""), minorUnit: 2, prefix: String((c && c.prefix) || ""), suffix: String((c && c.suffix) || "") };
  }

  // Each product's variants from /products/<handle>.js (the handles come
  // from the app's metafield, through the config); 20 products at most
  /** @param {string[]} ids @returns {Promise<Record<string, StoreProduct>>} */
  async function shopifyStoreData(ids) {
    /** @type {Record<string, StoreProduct>} */
    const out = {};
    const handles = config.products || {};
    const list = ids.filter((id) => /^\d+$/.test(id) && typeof handles[id] === "string").slice(0, 20);
    const currency = shopifyCurrency();
    await Promise.all(
      list.map(async (id) => {
        try {
          const { body } = await getJson(shopifyUrl("products/" + encodeURIComponent(handles[id]) + ".js"));
          const entry = { variations: /** @type {Record<string, StoreVariation>} */ ({}), currency };
          for (const v of (body && body.variants) || []) entry.variations[String(v.id)] = { inStock: !!v.available, price: String(v.price) };
          out[id] = entry;
        } catch (error) {
          report(error); // one missing product leaves the others
        }
      }),
    );
    return out;
  }

  // One /cart/add.js request for every item; then the theme is told
  /** @param {{ variantId: string, quantity: number }[]} items */
  async function shopifyAddToCart(items) {
    const res = await fetch(shopifyUrl("cart/add.js"), {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/json", Accept: "application/json" },
      body: JSON.stringify({
        items: items.slice(0, 10).map((i) => ({ id: Number(i.variantId), quantity: Math.max(1, Math.min(10, Number(i.quantity) || 1)) })),
      }),
    });
    const body = await res.json().catch(() => null);
    if (!res.ok) {
      const message = body && (body.description || body.message);
      throw new Error(message ? text(String(message)) : "The store couldn't add it to the cart.");
    }
    // no standard event: themes listen for their own, and some for these
    document.dispatchEvent(new CustomEvent("cart:refresh", { bubbles: true }));
    document.documentElement.dispatchEvent(new CustomEvent("kiroid:added-to-cart", { bubbles: true, detail: { items } }));
  }

  // The variant the theme's product form has chosen, if any
  /** @param {HTMLElement} button */
  function shopifyChosenVariation(button) {
    const selector = 'form[action*="/cart/add"] [name="id"]';
    const scope = button.closest("product-info, .product, section, form") || document;
    const input = /** @type {HTMLInputElement | null} */ (scope.querySelector(selector) || document.querySelector(selector));
    return input && /^\d+$/.test(input.value) ? input.value : "";
  }

  // ---- a custom site: the merchant's own functions (C5) ----

  /** @param {unknown} n */
  const quantity = (n) => Math.max(1, Math.min(10, Number(n) || 1));

  // Their stock and prices, kept to the protocol's shape (the room checks it
  // again); the config's currency when a product gives none
  /** @param {string[]} ids @returns {Promise<Record<string, StoreProduct>>} */
  async function customStoreData(ids) {
    /** @type {Record<string, StoreProduct>} */
    const out = {};
    if (typeof config.getStoreData !== "function") return out;
    const list = ids.filter((id) => ID.test(id)).slice(0, 100);
    if (!list.length) return out;
    const raw = await config.getStoreData(list);
    const c = config.currency;
    /** @type {StoreCurrency} */
    const fallback = {
      code: String((c && c.code) || ""),
      minorUnit: Number(c && c.minorUnit != null ? c.minorUnit : 2),
      prefix: String((c && c.prefix) || ""),
      suffix: String((c && c.suffix) || ""),
    };
    for (const id of list) {
      const p = raw && raw[id];
      if (!p || typeof p !== "object" || !p.variations || typeof p.variations !== "object") continue;
      /** @type {Record<string, StoreVariation>} */
      const variations = {};
      for (const [vid, v] of Object.entries(p.variations)) {
        if (ID.test(vid) && v && typeof v === "object") variations[vid] = { inStock: v.inStock === true, price: String(v.price) };
      }
      out[id] = { variations, currency: p.currency && typeof p.currency === "object" ? p.currency : fallback };
    }
    return out;
  }

  /** @param {CartItem[]} items */
  async function customAddToCart(items) {
    if (typeof config.addToCart !== "function") throw new Error("This store can't add to its cart from the fitting room yet.");
    const list = items.slice(0, 10).map((i) => ({ variantId: String(i.variantId), quantity: quantity(i.quantity) }));
    const result = await config.addToCart(list);
    if (!result || result.ok !== true)
      throw new Error((result && typeof result.error === "string" && result.error.slice(0, 300)) || "The store couldn't add it to the cart.");
    document.documentElement.dispatchEvent(new CustomEvent("kiroid:added-to-cart", { bubbles: true, detail: { items: list } }));
  }

  // The variant their size picker has chosen, else the button's own
  /** @param {HTMLElement} button */
  function customChosenVariation(button) {
    let v;
    if (typeof config.getVariant === "function") {
      try {
        v = config.getVariant(button);
      } catch (error) {
        report(error);
      }
    }
    const id = String(v || button.getAttribute("data-kiroid-variant") || "");
    return ID.test(id) ? id : "";
  }

  /** @type {{ storeData(ids: string[]): Promise<Record<string, StoreProduct>>, addToCart(items: CartItem[]): Promise<void>, chosenVariation(button: HTMLElement): string }} */
  let store = { storeData: wooStoreData, addToCart: wooAddToCart, chosenVariation: wooChosenVariation };

  // ---- the modal ----

  const STYLE = `
.kiroid-modal{position:fixed;inset:0;z-index:2147483000;display:flex;align-items:center;justify-content:center;background:rgba(2,2,3,.7);font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
.kiroid-modal__box{position:relative;width:min(1240px,calc(100vw - 48px));height:min(880px,calc(100dvh - 48px));border-radius:16px;overflow:hidden;background:#0d0d0f;box-shadow:0 24px 64px rgba(0,0,0,.45)}
.kiroid-modal__frame{display:block;width:100%;height:100%;border:0;background:#0d0d0f}
.kiroid-modal__status{position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:16px;padding:24px;text-align:center;color:#f5f5f6;background:#0d0d0f}
.kiroid-modal__status[hidden]{display:none}
.kiroid-modal__spinner{width:28px;height:28px;border:3px solid rgba(245,245,246,.2);border-top-color:#f5f5f6;border-radius:50%;animation:kiroid-spin .8s linear infinite}
.kiroid-modal__close{position:absolute;top:6px;right:8px;width:44px;height:44px;display:flex;align-items:center;justify-content:center;border:0;border-radius:10px;background:transparent;color:#f5f5f6;font-size:24px;line-height:1;cursor:pointer}
.kiroid-modal__close:focus-visible{outline:3px solid #5b7cff;outline-offset:2px}
.kiroid-modal__close[hidden]{display:none}
@keyframes kiroid-spin{to{transform:rotate(360deg)}}
@media (prefers-reduced-motion:reduce){.kiroid-modal__spinner{animation:none;border-top-color:rgba(245,245,246,.2)}}
@media (max-width:767px){.kiroid-modal__box{width:100vw;height:100dvh;border-radius:0}}
`;

  /** @type {{ root: HTMLElement, frame: HTMLIFrameElement, status: HTMLElement, close: HTMLButtonElement, button: HTMLElement, inert: Element[], overflow: string, timer: number } | null} */
  let open = null;

  function addStyle() {
    if (document.getElementById("kiroid-try-on-style")) return;
    const style = document.createElement("style");
    style.id = "kiroid-try-on-style";
    style.textContent = STYLE;
    document.head.appendChild(style);
  }

  /** @param {string} message @param {boolean} [busy] */
  function showStatus(message, busy) {
    if (!open) return;
    open.status.hidden = false;
    open.status.replaceChildren();
    if (busy) {
      const spinner = document.createElement("div");
      spinner.className = "kiroid-modal__spinner";
      open.status.appendChild(spinner);
    }
    const p = document.createElement("p");
    p.textContent = message;
    open.status.appendChild(p);
    open.close.hidden = false;
  }

  // `button`: where focus goes back to (the button, or what had focus when
  // Kiroid.open was called)
  /** @param {HTMLElement} button @param {string} productId @param {string} variation */
  function openRoom(button, productId, variation) {
    if (open) return;
    addStyle();
    const src =
      kiroid +
      "/embed/room?m=" + encodeURIComponent(config.merchantId) +
      "&p=" + encodeURIComponent(productId) +
      (variation ? "&v=" + encodeURIComponent(variation) : "");

    const root = document.createElement("div");
    root.className = "kiroid-modal";
    root.setAttribute("role", "dialog");
    root.setAttribute("aria-modal", "true");
    root.setAttribute("aria-label", "Try on Kiroid");
    const box = document.createElement("div");
    box.className = "kiroid-modal__box";
    const frame = document.createElement("iframe");
    frame.className = "kiroid-modal__frame";
    frame.title = "Kiroid fitting room";
    frame.src = src;
    frame.setAttribute("allow", "fullscreen");
    const status = document.createElement("div");
    status.className = "kiroid-modal__status";
    status.setAttribute("role", "status");
    const close = document.createElement("button");
    close.type = "button";
    close.className = "kiroid-modal__close";
    close.setAttribute("aria-label", "Close");
    close.textContent = "×";
    close.addEventListener("click", closeRoom);
    box.append(frame, status, close);
    root.appendChild(box);

    // everything else on the page is out of reach while it's open
    const inert = Array.from(document.body.children).filter((el) => !el.hasAttribute("inert"));
    inert.forEach((el) => el.setAttribute("inert", ""));
    document.body.appendChild(root);
    open = {
      root,
      frame,
      status,
      close,
      button,
      inert,
      overflow: document.documentElement.style.overflow,
      timer: window.setTimeout(() => showStatus("The fitting room didn't open. Check your connection and try again."), READY_TIMEOUT_MS),
    };
    document.documentElement.style.overflow = "hidden";
    showStatus("Opening the fitting room…", true);
    close.focus();
  }

  function closeRoom() {
    if (!open) return;
    const { root, inert, overflow, timer, button } = open;
    window.clearTimeout(timer);
    open = null;
    root.remove();
    inert.forEach((el) => el.removeAttribute("inert"));
    document.documentElement.style.overflow = overflow;
    button.focus();
  }

  document.addEventListener("keydown", (e) => {
    if (open && e.key === "Escape") {
      e.preventDefault();
      closeRoom();
    }
  });

  /** @param {Record<string, unknown>} m */
  function post(m) {
    if (open && open.frame.contentWindow) open.frame.contentWindow.postMessage(Object.assign({ kiroid: PROTOCOL }, m), roomOrigin || kiroid);
  }

  window.addEventListener("message", (e) => {
    if (!open || !isKiroid(e.origin) || e.source !== open.frame.contentWindow) return;
    roomOrigin = e.origin;
    const m = e.data;
    if (!m || typeof m !== "object" || m.kiroid !== PROTOCOL) return;
    const current = open;
    switch (m.type) {
      case "ready":
        window.clearTimeout(current.timer);
        current.status.hidden = true;
        current.close.hidden = true; // the room has its own Close
        current.frame.focus();
        break;
      case "want-store-data":
        store.storeData(Array.isArray(m.productIds) ? m.productIds.map(String) : [])
          .then((products) => post({ type: "store-data", products }))
          .catch(report);
        break;
      case "add-to-cart":
        store.addToCart(Array.isArray(m.items) ? m.items : [])
          .then(() => post({ type: "cart-result", ok: true, cartUrl: config.cartUrl }))
          .catch((error) => {
            post({ type: "cart-result", ok: false, cartUrl: config.cartUrl, error: error instanceof Error ? error.message : String(error) });
          });
        break;
      case "size-picked":
        current.button.dispatchEvent(new CustomEvent("kiroid:size-picked", { bubbles: true, detail: { variantId: String(m.variantId) } }));
        break;
      case "unavailable":
        // the room says why itself; a paused merchant's buttons go
        if (m.reason === "paused") {
          mapped = new Set();
          buttons().forEach((b) => b.setAttribute("hidden", ""));
        }
        break;
      case "close":
        closeRoom();
        break;
    }
  });

  // ---- the buttons ----

  function buttons() {
    return /** @type {HTMLElement[]} */ (Array.from(document.querySelectorAll(".kiroid-try-on[data-kiroid-product]")));
  }

  /** @type {Promise<boolean> | null} */
  let gpuReady = null;
  function hasWebGpu() {
    if (!gpuReady) {
      const gpu = /** @type {Navigator & { gpu?: { requestAdapter(): Promise<unknown> } }} */ (navigator).gpu;
      gpuReady = gpu ? gpu.requestAdapter().then((a) => !!a, () => false) : Promise.resolve(false);
    }
    return gpuReady;
  }
  let gpu = false;

  // A custom site's mapped products (C7): null until read, and for the
  // plugins, whose buttons are only printed on mapped products
  /** @type {Set<string> | null} */
  let mapped = null;
  const custom = () => config.platform === "custom";

  async function readMapping() {
    if (!custom()) return;
    try {
      const res = await fetch(kiroid + "/api/merchants/" + encodeURIComponent(config.merchantId) + "/products", {
        credentials: "omit",
        headers: { Accept: "application/json" },
      });
      const body = res.ok ? await res.json() : null;
      mapped = new Set(body && body.status === "active" && body.products ? Object.keys(body.products) : []);
    } catch (error) {
      mapped = new Set();
      report(error);
    }
  }

  /** @param {string} productId */
  function canOpen(productId) {
    return gpu && ID.test(productId) && (!custom() || (mapped !== null && mapped.has(productId)));
  }

  /** @type {WeakSet<HTMLElement>} */
  const wired = new WeakSet();

  // Every button: its click handler once, shown when its room can open
  function update() {
    for (const button of buttons()) {
      if (!wired.has(button)) {
        wired.add(button);
        button.addEventListener("click", (e) => {
          e.preventDefault();
          try {
            const productId = button.getAttribute("data-kiroid-product") || config.productId || "";
            if (canOpen(productId)) openRoom(button, productId, store.chosenVariation(button));
          } catch (error) {
            report(error);
          }
        });
      }
      const productId = button.getAttribute("data-kiroid-product") || "";
      if (!gpu) continue; // no WebGPU here: the buttons stay hidden
      // the plugins print buttons only on mapped products (their own IDs are numbers)
      if (custom() ? canOpen(productId) : true) button.removeAttribute("hidden");
      else button.setAttribute("hidden", "");
    }
  }

  // Buttons a single-page app adds later (custom sites)
  function watch() {
    let queued = false;
    new MutationObserver(() => {
      if (queued) return;
      queued = true;
      requestAnimationFrame(() => {
        queued = false;
        update();
      });
    }).observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ["data-kiroid-product"] });
  }

  let started = false;
  /** @param {Config} next */
  function boot(next) {
    if (!next || typeof next !== "object") return;
    let origin;
    try {
      origin = new URL(next.kiroidUrl).origin;
    } catch {
      return;
    }
    if (started && origin !== kiroid) return; // one Kiroid per page
    config = next;
    kiroid = origin;
    roomOrigin = origin;
    store =
      config.platform === "shopify"
        ? { storeData: shopifyStoreData, addToCart: shopifyAddToCart, chosenVariation: shopifyChosenVariation }
        : config.platform === "custom"
          ? { storeData: customStoreData, addToCart: customAddToCart, chosenVariation: customChosenVariation }
          : { storeData: wooStoreData, addToCart: wooAddToCart, chosenVariation: wooChosenVariation };
    if (started) {
      refresh().catch(report);
      return;
    }
    started = true;
    const go = () => {
      Promise.all([hasWebGpu(), readMapping()])
        .then(([ok]) => {
          gpu = ok;
          update();
          if (custom()) watch();
        })
        .catch(report);
    };
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", go);
    else go();
  }

  async function refresh() {
    if (!started) return;
    await readMapping();
    update();
  }

  /** @type {KiroidApi} */
  w.Kiroid = {
    init: (next) => {
      try {
        boot(next);
      } catch (error) {
        report(error);
      }
    },
    refresh: () => refresh().catch(report),
    open: (target) => {
      if (!started || !target) return;
      const productId = String(target.productId || "");
      const variantId = String(target.variantId || "");
      if (!canOpen(productId)) return;
      const back = document.activeElement instanceof HTMLElement ? document.activeElement : document.body;
      openRoom(back, productId, ID.test(variantId) ? variantId : "");
    },
  };

  if (w.kiroidTryOn) boot(w.kiroidTryOn);
  // a config set after this script, before the page finished loading
  else if (document.readyState === "loading")
    document.addEventListener("DOMContentLoaded", () => {
      if (!started && w.kiroidTryOn) boot(w.kiroidTryOn);
    });
})();
