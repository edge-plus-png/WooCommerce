import { mountNmiPayments } from "@nmipayments/nmi-pay";

/* global EdgeNmi */
(function () {
  const $ = window.jQuery;

  let mountedEl = null;
  let paymentComponent = null;
  let walletComponent = null;
  let handlersBound = false;
  let blocksContext = null;
  let blocksPending = null;

  function finishBlocks(error = null) {
    if (!blocksPending) return;
    const pending = blocksPending;
    blocksPending = null;
    clearTimeout(pending.timer);
    if (error) {
      pending.reject(new Error(error));
      return;
    }
    const fields = {};
    document.querySelectorAll('[data-edge-nmi-blocks] input[name^="edge_nmi_"]').forEach((input) => {
      fields[input.name] = input.value;
    });
    pending.resolve(fields);
  }

  let paymentToken = "";
  let tokenWaitTimer = null;
  let waitingForToken = false;
  let activeThreeDSUi = null;
  let activeThreeDSGateway = null;
  let activeThreeDSRunId = 0;
  let checkoutAttemptGeneration = 0;
  let checkoutSubmitted = false;
  let preparationContext = "";
  let threeDSAuthentication = null;
  let threeDSRequestAmount = "";
  let threeDSRequestCurrency = "";
  let threeDSSessionId = "";
  let attemptTimeline = [];
  let clientTraceId = "";
  let checkoutAttemptInFlight = false;
  let resumeCheckoutSubmit = false;
  let threeDSHandoffActive = false;
  let gatewayScriptPromise = null;



  function log(...args) {
    if (window.EdgeNmi && window.EdgeNmi.debug) {
      console.log("[edge-nmi]", ...args);
    }
  }

  function currentGatewaySelected() {
    if (blocksContext) return blocksContext.active;
    const chosen = document.querySelector(
      'input[name="payment_method"]:checked'
    );
    return chosen && chosen.value === "edge_nmi";
  }

  function triggerCheckoutSubmit() {
    if (blocksContext) {
      if (blocksPending && handleCheckoutSubmit() === true) finishBlocks();
      return;
    }
    const form = getCheckoutForm();
    if (form?.id === "order_review") {
      form.requestSubmit();
      return;
    }
    if ($) {
      $(form).trigger("submit");
      return;
    }

    form?.submit();
  }

  function getCheckoutForm() {
    return document.querySelector("form.checkout, form#order_review");
  }

  function walletsEnabled() {
    return !!(window.EdgeNmi?.applePayEnabled || window.EdgeNmi?.googlePayEnabled);
  }

  function setWalletSectionVisible(isVisible) {
    const section = document.getElementById("edge-nmi-wallet-section");
    if (!section) return;

    section.hidden = !isVisible;
    section.setAttribute("aria-hidden", isVisible ? "false" : "true");
  }

  function buildPaymentMethods() {
    return ["card"];
  }

  function buildWalletPaymentMethods() {
    const methods = [];

    if (window.EdgeNmi?.applePayEnabled) {
      methods.push("apple-pay");
    }

    if (window.EdgeNmi?.googlePayEnabled) {
      methods.push("google-pay");
    }

    return methods;
  }

  function normalizeAmount(value, decimals = Number(window.EdgeNmi?.decimals ?? 2)) {
    const amount = Number(value);
    return Number.isFinite(amount) ? amount.toFixed(decimals) : (0).toFixed(decimals);
  }







  function getCheckoutContext() {
    if (blocksContext) return blocksContext;
    const context = document.getElementById("edge-nmi-checkout-context");
    return {
      amount: context?.dataset.amount ?? window.EdgeNmi.amount,
      currency: context?.dataset.currency ?? window.EdgeNmi.currency,
      decimals: Number(context?.dataset.decimals ?? window.EdgeNmi.decimals ?? 2),
      billing: JSON.parse(context?.dataset.billing || "{}"),
    };
  }

  function getCheckoutAmount() {
    const context = getCheckoutContext();
    return normalizeAmount(context.amount, context.decimals ?? 2);
  }

  function getWalletCountryCode() {
    const billingCountry = readBilling().country || "";
    const configuredCountry =
      String(window.EdgeNmi?.walletCountryCode || "").trim().toUpperCase();
    const country = billingCountry || configuredCountry || "US";

    return country.slice(0, 2).toUpperCase();
  }

  function buildExpressCheckoutConfig() {
    return {
      amount: getCheckoutAmount(),
      currency: String(getCheckoutContext().currency),
      countryCode: getWalletCountryCode(),
      emailRequired: true,
      billingRequired: true,
      googlePay: {
        buttonType: "pay",
        totalPriceStatus: "FINAL",
        billingAddressParameters: {
          format: "FULL",
          phoneNumberRequired: false,
        },
      },
      applePay: {
        buttonType: "check-out",
        totalLabel: String(window.EdgeNmi?.merchantName || "Store"),
      },
    };
  }

  function syncExpressCheckoutConfig() {
    if (
      !walletComponent ||
      !walletsEnabled() ||
      typeof walletComponent.updateExpressCheckoutConfig !== "function"
    ) {
      return;
    }

    const config = buildExpressCheckoutConfig();
    window.EdgeNmi.amount = config.amount;
    walletComponent.updateExpressCheckoutConfig(config);
    recordStage("wallet_amount_synced", { amount: config.amount });
  }

  function setHidden(id, value) {
    const el = document.getElementById(id);
    if (el) el.value = value || "";
  }

  function applyThreeDSRequestEvidence() {
    setHidden("edge_nmi_3ds_request_amount", threeDSRequestAmount);
    setHidden("edge_nmi_3ds_request_currency", threeDSRequestCurrency);
  }

  function captureThreeDSRequestEvidence(amount, currency) {
    threeDSRequestAmount = normalizeAmount(amount || "");
    threeDSRequestCurrency = String(currency || "").trim().toUpperCase();
    applyThreeDSRequestEvidence();
  }

  function normalizeThreeDSAuthentication(result) {
    const candidates = [result, result?.data, result?.response].filter(
      (candidate) => candidate && typeof candidate === "object"
    );
    const read = (...keys) => {
      for (const candidate of candidates) {
        for (const key of keys) {
          if (candidate[key] !== undefined && candidate[key] !== null) {
            return String(candidate[key]);
          }
        }
      }
      return "";
    };

    return {
      eci: read("eci"),
      cavv: read("cavv"),
      xid: read("xid"),
      cardHolderAuth: read("cardHolderAuth", "cardholderAuth", "cardholder_auth"),
      threeDsVersion: read("threeDsVersion", "threeDSVersion", "three_ds_version"),
      directoryServerId: read("directoryServerId", "directory_server_id"),
      cardHolderInfo: read("cardHolderInfo", "cardholderInfo", "cardholder_info"),
    };
  }

  function applyThreeDSAuthentication(authentication) {
    if (!authentication) return;
    setHidden("edge_nmi_eci", authentication.eci);
    setHidden("edge_nmi_cavv", authentication.cavv);
    setHidden("edge_nmi_xid", authentication.xid);
    setHidden("edge_nmi_cardholder_auth", authentication.cardHolderAuth);
    setHidden("edge_nmi_3ds_version", authentication.threeDsVersion);
    setHidden("edge_nmi_ds_id", authentication.directoryServerId);
  }

  function getCurrentToken() {
    if (paymentToken) return paymentToken;
    const hidden = document.getElementById("edge_nmi_payment_token");
    return hidden && hidden.value ? hidden.value.trim() : "";
  }

  function ensureClientTraceId() {
    if (!clientTraceId) {
      const hidden = document.getElementById("edge_nmi_client_trace");
      if (hidden && hidden.value) {
        clientTraceId = String(hidden.value).trim();
      } else {
        clientTraceId =
          "EDGE-" +
          Date.now().toString(36).toUpperCase() +
          "-" +
          Math.random().toString(36).slice(2, 8).toUpperCase();
        setHidden("edge_nmi_client_trace", clientTraceId);
      }
    }
    return clientTraceId;
  }

  function setCustomerStatus(text) {
    const el = document.getElementById("edge-nmi-customer-status");
    if (el) {
      el.textContent = text;
    }
  }

  function displayCardholderInfo(text) {
    let el = document.getElementById("edge-nmi-cardholder-info");
    if (!text) {
      el?.remove();
      return;
    }
    if (!el) {
      const mount = document.getElementById("edge-nmi-threeds");
      if (!mount) return;
      el = document.createElement("p");
      el.id = "edge-nmi-cardholder-info";
      el.setAttribute("role", "status");
      mount.insertAdjacentElement("afterend", el);
    }
    // Issuer-provided display text is never interpreted as HTML or posted.
    el.textContent = text;
  }

  function collectThreeDSDeviceData() {
    let javaEnabled = false;
    try {
      javaEnabled = typeof window.navigator.javaEnabled === "function" && window.navigator.javaEnabled();
    } catch (_err) {
      // Java is unavailable in many browsers; this is device data, not a gate.
    }
    return {
      browserJavaEnabled: String(javaEnabled),
      browserJavascriptEnabled: String(true),
      browserLanguage: window.navigator.language || window.navigator.userLanguage,
      browserColorDepth: String(window.screen.colorDepth),
      browserScreenHeight: String(window.screen.height),
      browserScreenWidth: String(window.screen.width),
      browserTimeZone: String(new Date().getTimezoneOffset()),
      deviceChannel: "Browser",
    };
  }

  function ensureDebugPanel() {
    const params = new URLSearchParams(window.location.search || "");
    const explicitlyEnabled = params.get("edge_nmi_debug") === "1";

    if (!explicitlyEnabled && !window.EdgeNmi?.debugPanel) {
      return null;
    }
    if (!document.body) {
      return null;
    }

    let panel = document.getElementById("edge-nmi-debug-panel");
    if (panel) {
      return panel;
    }

    panel = document.createElement("div");
    panel.id = "edge-nmi-debug-panel";
    panel.style.cssText = [
      "position:fixed",
      "right:16px",
      "bottom:16px",
      "z-index:999999",
      "width:min(460px,calc(100vw - 32px))",
      "max-height:42vh",
      "overflow:auto",
      "background:#111827",
      "color:#f9fafb",
      "border:1px solid rgba(255,255,255,.18)",
      "border-radius:12px",
      "box-shadow:0 18px 48px rgba(0,0,0,.28)",
      "font:12px/1.45 ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace",
      "padding:12px",
      "white-space:normal",
    ].join(";");
    document.body.appendChild(panel);
    return panel;
  }

  function escapeHtml(value) {
    return String(value ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#039;");
  }

  function renderDebugPanel() {
    const panel = ensureDebugPanel();
    if (!panel) {
      return;
    }

    const recent = attemptTimeline.slice(-14).reverse();
    const rows = recent
      .map((entry) => {
        const time = entry.at ? entry.at.slice(11, 19) : "";
        const context = entry.context ? " " + JSON.stringify(entry.context).slice(0, 180) : "";
        return `<div style="padding:3px 0;border-top:1px solid rgba(255,255,255,.08);"><strong>${escapeHtml(time)}</strong> ${escapeHtml(entry.stage)}${escapeHtml(context)}</div>`;
      })
      .join("");

    panel.innerHTML = `
      <div style="display:flex;justify-content:space-between;gap:10px;align-items:center;margin-bottom:6px;">
        <strong>edge+ checkout debug</strong>
        <span style="color:#93c5fd;">${escapeHtml(ensureClientTraceId())}</span>
      </div>
      <div style="color:#d1d5db;margin-bottom:6px;">Last stage: ${escapeHtml(recent[0]?.stage || "none")}</div>
      ${rows || '<div style="color:#9ca3af;">Waiting for checkout events...</div>'}
    `;
  }

  function collectBrowserContext() {
    return { origin: window.location.origin, language: navigator.language, traceId: ensureClientTraceId() };
  }

  function captureEmbeddedFrameContext(stage = "nmi_iframe_context") {
    if (!window.EdgeNmi?.debug) return;
    beacon(stage, "", { count: document.querySelectorAll("#edge-nmi-payment-component iframe, #edge-nmi-wallet-component iframe, #edge-nmi-threeds iframe").length });
  }















  function beacon(stage, message = "", context = {}) {
    if (!window.EdgeNmi?.debug) return;
    try {
      const url = window.EdgeNmi?.beaconUrl;
      if (!url) return;

      const payload = {
        nonce: window.EdgeNmi?.beaconNonce || "",
        trace_id: ensureClientTraceId(),
        stage,
        message,
        context,
        at: new Date().toISOString(),
      };

      const body = JSON.stringify(payload);
      if (navigator.sendBeacon) {
        const blob = new Blob([body], { type: "application/json" });
        navigator.sendBeacon(url, blob);
        return;
      }

      fetch(url, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body,
        keepalive: true,
      }).catch(() => {});
    } catch (_err) {
      // no-op
    }
  }



  function recordStage(stage, context = null) {
    if (!window.EdgeNmi?.debug) return;
    const entry = { stage, at: new Date().toISOString() };
    if (context && typeof context === "object") {
      entry.context = context;
    }

    attemptTimeline.push(entry);
    if (attemptTimeline.length > 50) {
      attemptTimeline = attemptTimeline.slice(-50);
    }

    setHidden("edge_nmi_attempt_timeline", JSON.stringify(attemptTimeline));
    renderDebugPanel();
    log("stage", stage, context || "");

    if (window.EdgeNmi?.stageBeaconEnabled) {
      beacon("stage_" + stage, "checkout stage", {
        stageContext: context || {},
        recentStages: attemptTimeline.slice(-8),
      });
    }
  }

  function showWooError(message) {
    setCheckoutProcessing(false);
    checkoutAttemptInFlight = false;
    checkoutSubmitted = false;
    resumeCheckoutSubmit = false;
    threeDSHandoffActive = false;
    setCustomerStatus(message + " Reference: " + ensureClientTraceId());

    if (blocksContext) {
      finishBlocks(message);
      return;
    }
    const $form = $(getCheckoutForm());
    if (!$form.length) {
      alert(message);
      return;
    }

    $(
      ".woocommerce-NoticeGroup-checkout, .woocommerce-error, .woocommerce-message"
    ).remove();

    const noticeGroup = document.createElement("div");
    noticeGroup.className = "woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout";

    const list = document.createElement("ul");
    list.className = "woocommerce-error";
    list.setAttribute("role", "alert");

    const item = document.createElement("li");
    item.textContent = String(message || "Payment could not be processed.");

    list.appendChild(item);
    noticeGroup.appendChild(list);
    $form[0].insertBefore(noticeGroup, $form[0].firstChild);

    $("html, body").animate({ scrollTop: $form.offset().top - 80 }, 250);
  }

  function setPlaceOrderUi(isProcessing) {
    const form = getCheckoutForm();
    if (!form) return;

    const button =
      form.querySelector("#place_order") ||
      form.querySelector('button[name="woocommerce_checkout_place_order"]');
    if (!button) return;

    let status = form.querySelector("#edge-nmi-inline-status");
    if (!status) {
      status = document.createElement("div");
      status.id = "edge-nmi-inline-status";
      status.style.marginTop = "10px";
      status.style.fontSize = "15px";
      status.style.fontWeight = "600";
      status.style.color = "#1f2937";
      button.insertAdjacentElement("afterend", status);
    }

    if (isProcessing) {
      if (!button.dataset.edgeNmiOriginalText) {
        button.dataset.edgeNmiOriginalText = button.textContent || "Place order";
      }
      button.disabled = true;
      button.textContent = "Processing payment...";
      status.textContent = "Processing payment securely. Please keep this page open.";
      return;
    }

    button.disabled = false;
    if (button.dataset.edgeNmiOriginalText) {
      button.textContent = button.dataset.edgeNmiOriginalText;
    }
    status.remove();
  }

  function setCardProcessingMask(isProcessing) {
    const cardEntry = document.getElementById("edge-nmi-card-entry");
    const cardFields = document.getElementById("edge-nmi-payment-component");
    const mask = document.getElementById("edge-nmi-card-processing-mask");

    if (cardEntry) {
      cardEntry.classList.toggle("edge-nmi-card-processing", isProcessing);
    }
    if (cardFields) {
      cardFields.setAttribute("aria-hidden", isProcessing ? "true" : "false");
      if ("inert" in cardFields) {
        cardFields.inert = isProcessing;
      }
    }
    if (mask) {
      mask.setAttribute("aria-hidden", isProcessing ? "false" : "true");
    }
  }

  function setCheckoutProcessing(isProcessing) {
    setPlaceOrderUi(isProcessing);
    setCardProcessingMask(isProcessing);
    const form = getCheckoutForm();
    if (form) {
      if (isProcessing) form.setAttribute("aria-busy", "true");
      else form.removeAttribute("aria-busy");
    }
  }

  function resetHiddenFields() {
    setHidden("edge_nmi_payment_token", "");

    // 3DS fields we POST to PHP, then PHP forwards to NMI
    setHidden("edge_nmi_eci", "");
    setHidden("edge_nmi_cavv", "");
    setHidden("edge_nmi_xid", "");
    setHidden("edge_nmi_cardholder_auth", "");
    setHidden("edge_nmi_3ds_version", "");
    setHidden("edge_nmi_transaction_session_id", "");
    setHidden("edge_nmi_ds_id", "");
    threeDSRequestAmount = "";
    threeDSRequestCurrency = "";
    applyThreeDSRequestEvidence();
    attemptTimeline = [];
    setHidden("edge_nmi_attempt_timeline", "[]");
  }









  function loadGatewayScript() {
    if (window.Gateway && typeof window.Gateway.create === "function") return Promise.resolve();
    if (gatewayScriptPromise) return gatewayScriptPromise;
    const src = "https://secure.networkmerchants.com/js/v1/Gateway.js";
    gatewayScriptPromise = new Promise((resolve, reject) => {
      const existing = document.querySelector(`script[src="${src}"]`);
      const script = existing || document.createElement("script");
      const fail = () => {
        clearTimeout(timer);
        gatewayScriptPromise = null;
        if (!existing) script.remove();
        reject(new Error("NMI Gateway.js could not load."));
      };
      const timer = setTimeout(fail, 10000);
      script.addEventListener("error", fail, { once: true });
      script.addEventListener("load", () => {
        clearTimeout(timer);
        if (window.Gateway && typeof window.Gateway.create === "function") resolve();
        else fail();
      }, { once: true });
      if (!existing) {
        script.src = src;
        script.async = true;
        document.head.appendChild(script);
      }
    });
    return gatewayScriptPromise;
  }

  function destroyPaymentMount() {

    if (paymentComponent && typeof paymentComponent.destroy === "function") {
      try {
        paymentComponent.destroy();
      } catch (_err) {
        // no-op
      }
    }

    paymentComponent = null;
    paymentToken = "";
    setHidden("edge_nmi_payment_token", "");
  }

  function destroyWalletMount() {
    if (walletComponent && typeof walletComponent.destroy === "function") {
      try {
        walletComponent.destroy();
      } catch (_err) {
        // no-op
      }
    }

    walletComponent = null;
  }













  async function beginSecureCheckout(payload) {
    const generation = checkoutAttemptGeneration;
    const isCurrent = () => generation === checkoutAttemptGeneration && checkoutAttemptInFlight && currentGatewaySelected();
    threeDSHandoffActive = true;
    try {
      await loadGatewayScript();
      if (!isCurrent()) return;
      const sessionId = await ensureThreeDSSession();
      if (!isCurrent()) return;
      if (sessionId) {
        threeDSSessionId = sessionId;
        payload.transactionSessionId = sessionId;
        setHidden("edge_nmi_transaction_session_id", sessionId);
      }
      if (window.EdgeNmi.threeDsEnabled === false) {
        resumeCheckoutSubmit = true;
        triggerCheckoutSubmit();
      } else {
        startThreeDS(payload);
      }
    } catch (error) {
      if (!isCurrent()) return;
      recordStage("verification_unavailable", { message: error.message });
      resetCheckoutAttempt({ remount: true });
      showWooError("Secure verification could not start. Please try again.");
    }
  }

  function resetCheckoutAttempt(options = {}) {
    const { remount = false, statusMessage = "" } = options;
    checkoutAttemptGeneration += 1;
    finishBlocks(statusMessage || "Payment details changed. Please try again.");
    waitingForToken = false;
    clearTimeout(tokenWaitTimer);
    tokenWaitTimer = null;

    paymentToken = "";
    checkoutSubmitted = false;
    preparationContext = "";
    threeDSAuthentication = null;
    threeDSSessionId = "";
    checkoutAttemptInFlight = false;
    resumeCheckoutSubmit = false;
    // Invalidate callbacks from any 3DS UI that is being torn down. Some ACS
    // frames can emit a late completion after their parent UI is unmounted.
    activeThreeDSRunId += 1;
    if (remount && activeThreeDSUi && typeof activeThreeDSUi.unmount === "function") {
      try {
        activeThreeDSUi.unmount();
      } catch (_err) {
        // no-op
      }
    }
    activeThreeDSUi = remount ? null : activeThreeDSUi;
    activeThreeDSGateway = remount ? null : activeThreeDSGateway;
    if (remount) {
      destroyPaymentMount();
      destroyWalletMount();
    }

    setCheckoutProcessing(false);
    resetHiddenFields();

    if (statusMessage) {
      setCustomerStatus(statusMessage + " Reference: " + ensureClientTraceId());
    }

    if (remount) {
      mountedEl = null;
      setTimeout(tick, 50);
    }
  }

  function isKountEnabled() {
    const val = window.EdgeNmi?.kountEnabled;
    return val === true || val === 1 || val === "1" || val === "yes";
  }

  async function ensureThreeDSSession() {
    if (!isKountEnabled()) return "";
    if (threeDSSessionId) return threeDSSessionId;
    const session = await window.Gateway.create(window.EdgeNmi.tokenizationKey).getKount().createSession();
    if (!session) throw new Error("NMI did not return a Kount session.");
    return String(session);
  }

  function startThreeDS(payload, context = {}) {
    if (!checkoutAttemptInFlight || !currentGatewaySelected()) return false;
    try {
      if (!window.Gateway || typeof window.Gateway.create !== "function") {
        throw new Error("Gateway.js is not ready");
      }

      const threeDSContainer = document.getElementById("edge-nmi-threeds");
      if (!threeDSContainer) {
        throw new Error("3DS container is missing");
      }

      if (activeThreeDSUi && typeof activeThreeDSUi.unmount === "function") {
        try {
          activeThreeDSUi.unmount();
        } catch (_err) {
          // no-op
        }
      }

  
      threeDSContainer.innerHTML = "";
      displayCardholderInfo("");
      const runId = ++activeThreeDSRunId;
      let terminalEventHandled = false;
      activeThreeDSGateway = window.Gateway.create(window.EdgeNmi.tokenizationKey);
      activeThreeDSUi = activeThreeDSGateway.get3DSecure().createUI({
          ...collectThreeDSDeviceData(),
          ...payload,
        });

      const handleThreeDSFailure = (err, source) => {
        if (terminalEventHandled || runId !== activeThreeDSRunId) return;
        displayCardholderInfo(normalizeThreeDSAuthentication(err).cardHolderInfo);
        terminalEventHandled = true;
        recordStage("3ds_failed", {
          message: err?.message || "",
          code: err?.code || err?.type || "",
          source,
        });
        log("3DS failed", err);
        resetCheckoutAttempt({
          remount: true,
          statusMessage: "Your bank could not verify this payment. Please try again.",
        });
        showWooError(
          "3D Secure authentication failed. Please try again or use another card."
        );
      };

      // Gateway.js reports some payer-authentication failures on the gateway
      // rather than ThreeDSecureUI. Listen to both terminal-event channels.
      activeThreeDSGateway.on("error", (err) => {
        handleThreeDSFailure(err, "gateway_error");
      });

      activeThreeDSUi.on("challenge", () => {
        if (terminalEventHandled || runId !== activeThreeDSRunId) return;
        recordStage("3ds_started");
        setCustomerStatus("Your bank is verifying your payment. Complete the bank window.");
      });

      activeThreeDSUi.on("complete", (result) => {
        if (terminalEventHandled || runId !== activeThreeDSRunId) return;
        terminalEventHandled = true;
        log("3DS complete", result);
        
        threeDSAuthentication = normalizeThreeDSAuthentication(result);
        displayCardholderInfo(threeDSAuthentication.cardHolderInfo);
        recordStage("3ds_completed", {
          eci: threeDSAuthentication.eci,
          hasCavv: !!threeDSAuthentication.cavv,
          hasXid: !!threeDSAuthentication.xid,
          cardHolderAuth: threeDSAuthentication.cardHolderAuth,
          version: threeDSAuthentication.threeDsVersion,
        });

        applyThreeDSAuthentication(threeDSAuthentication);

        resumeCheckoutSubmit = true;
        recordStage("submit_resumed_after_3ds");
        setCustomerStatus("Step 3 of 3: Finalizing your order...");
        setCheckoutProcessing(true);
        triggerCheckoutSubmit();

        if (activeThreeDSUi && typeof activeThreeDSUi.unmount === "function") {
          activeThreeDSUi.unmount();
        }
        activeThreeDSUi = null;
      });

      activeThreeDSUi.on("failure", (err) => {
        handleThreeDSFailure(err, "ui_failure");
      });

      // Some Gateway.js builds surface terminal 3DS errors on the UI object
      // even though the public integration guide shows them on the gateway.
      // Listen on both objects and let handleThreeDSFailure de-duplicate them.
      activeThreeDSUi.on("error", (err) => {
        handleThreeDSFailure(err, "ui_error");
      });

      activeThreeDSUi.start("#edge-nmi-threeds");
      recordStage("3ds_start_called", context);
      return true;
    } catch (err) {
      recordStage("3ds_start_error", { message: err?.message || "", ...context });

      resetCheckoutAttempt({
        remount: true,
        statusMessage: "Please re-enter your card details before trying again.",
      });
      beacon("3ds_start_error", "3DS session initialization failed", { ...context });
      showWooError(
        "3D Secure session could not be initialized. Please retry in a few seconds."
      );
      return false;
    }
  }

  function readBilling() {
    if (blocksContext) return blocksContext.billing;
    const orderBilling = getCheckoutContext().billing || {};
    const field = (id, key) => {
      const input = document.getElementById(id);
      return input ? String(input.value || "").trim() : String(orderBilling[key] || "");
    };
    return {
      firstName: field("billing_first_name", "firstName"),
      lastName: field("billing_last_name", "lastName"),
      email: field("billing_email", "email"),
      phone: field("billing_phone", "phone"),
      address1: field("billing_address_1", "address1"),
      address2: field("billing_address_2", "address2"),
      city: field("billing_city", "city"),
      postalCode: field("billing_postcode", "postalCode"),
      country: field("billing_country", "country"),
    };
  }

  function handleExpressCheckout(data) {
    if (checkoutAttemptInFlight || resumeCheckoutSubmit) return;
    const walletToken = data?.token ? String(data.token).trim() : "";

    if (!walletToken) {
      recordStage("wallet_token_missing");
      showWooError("Apple Pay / Google Pay could not create a payment token. Please try again.");
      return;
    }

    const walletAmount = getCheckoutAmount();
    window.EdgeNmi.amount = walletAmount;
    syncExpressCheckoutConfig();

    paymentToken = walletToken;
    checkoutSubmitted = false;
    preparationContext = "";
    threeDSAuthentication = null;
    threeDSSessionId = "";
    setHidden("edge_nmi_payment_token", walletToken);
    setHidden("edge_nmi_eci", "");
    setHidden("edge_nmi_cavv", "");
    setHidden("edge_nmi_xid", "");
    setHidden("edge_nmi_cardholder_auth", "");
    setHidden("edge_nmi_3ds_version", "");
    setHidden("edge_nmi_ds_id", "");
    setHidden("edge_nmi_transaction_session_id", "");
    threeDSRequestAmount = "";
    threeDSRequestCurrency = "";
    applyThreeDSRequestEvidence();
    recordStage("wallet_tokenized", { amount: walletAmount });
    setCustomerStatus("Wallet details received. Processing your payment...");
    setCheckoutProcessing(true);
    triggerCheckoutSubmit();
  }

  function mountIfNeeded() {
    const container = document.getElementById("edge-nmi-payment-component");
    const walletContainer = document.getElementById("edge-nmi-wallet-component");
    const threeDSContainer = document.getElementById("edge-nmi-threeds");

    if (!container || !threeDSContainer) return;
    if (!currentGatewaySelected()) return;

    if (!window.EdgeNmi || !window.EdgeNmi.tokenizationKey) {
      container.innerHTML =
        '<div style="padding:10px;border:1px solid #f00;">Missing tokenization key</div>';
      return;
    }

    if (checkoutAttemptInFlight || resumeCheckoutSubmit) {
      if (mountedEl === container) {
        syncExpressCheckoutConfig();
      }
      recordStage("remount_skipped_attempt_active");
      return;
    }

    // Woo may replace DOM nodes, so remount only when the node changes.
    if (mountedEl === container) {
      syncExpressCheckoutConfig();
      return;
    }
    destroyPaymentMount();
    destroyWalletMount();
    mountedEl = container;

    mountedEl.innerHTML = "";
    setWalletSectionVisible(false);
    if (walletContainer) {
      walletContainer.innerHTML = "";
    }
    threeDSContainer.innerHTML = "";

    resetCheckoutAttempt();
    setCustomerStatus("Enter your card details, then select Place order.");
    recordStage("checkout_loaded");
    // ----------------------------
    // Mount PAYMENT component
    // ----------------------------
    paymentComponent = mountNmiPayments(mountedEl, {
      tokenizationKey: window.EdgeNmi.tokenizationKey,
      layout: "multiLine",
      paymentMethods: buildPaymentMethods(),
      expressCheckoutConfig: buildExpressCheckoutConfig(),
      allowedCardTypes: window.EdgeNmi.allowedCardTypes || [],

      onFieldsAvailable: () => {
        if (mountedEl !== container) return;
        recordStage("payment_fields_ready");
        log("payment fields ready");
      },

      onChange: (data) => {
        if (mountedEl !== container) return;
        paymentToken = data && data.complete && data.token ? data.token : "";
        setHidden("edge_nmi_payment_token", paymentToken);
        if (paymentToken) {
          recordStage("tokenized");
          if (waitingForToken) {
            waitingForToken = false;
            clearTimeout(tokenWaitTimer);
            tokenWaitTimer = null;
            if (!currentGatewaySelected()) {
              resetCheckoutAttempt({ remount: true });
              return;
            }
            checkoutAttemptInFlight = false;
            triggerCheckoutSubmit();
          }
        }
        log("payment complete=", !!data?.complete, "token=", paymentToken ? "(set)" : "(empty)");
      },
    });

    if (walletContainer && walletsEnabled()) {
      const walletMethods = buildWalletPaymentMethods();
      if (walletMethods.length) {
        walletComponent = mountNmiPayments(walletContainer, {
          tokenizationKey: window.EdgeNmi.tokenizationKey,
          layout: "multiLine",
          paymentMethods: walletMethods,
          expressCheckoutConfig: buildExpressCheckoutConfig(),
          allowedCardTypes: window.EdgeNmi.allowedCardTypes || [],
          onFieldsAvailable: () => {
        if (mountedEl !== container) return;
            setWalletSectionVisible(true);
            setCustomerStatus(
              "Use the wallet option above, or enter your card details and select Place order."
            );
            recordStage("wallet_fields_ready");
            log("wallet fields ready");
          },
          onExpressCheckout: handleExpressCheckout,
        });
        recordStage("wallet_component_mounted", { methods: walletMethods });
      }
    }

  }

  function bindBlockerOnce() {
    if (handlersBound || !$) return;
    handlersBound = true;

    // The saved-order form posts normally; it does not emit WooCommerce's
    // Classic checkout gateway event. Capture before core blocks the form.
    document.querySelector("form#order_review")?.addEventListener("submit", (event) => {
      if (!currentGatewaySelected()) return;
      mountIfNeeded();
      if (handleCheckoutSubmit() !== true) {
        event.preventDefault();
        event.stopImmediatePropagation();
      }
    }, true);

    $(document.body)
      .on("updated_checkout.edgeNmi payment_method_selected.edgeNmi", tick)
      .off("checkout_error.edgeNmi")
      .on("checkout_error.edgeNmi", function () {
        if (!currentGatewaySelected()) return;

        const hadSecureStepState = !!getCurrentToken() || !!threeDSAuthentication;
        recordStage("checkout_error_event", { hadSecureStepState });
        beacon("checkout_error_event", "Woo checkout returned an error", {
          hadSecureStepState,
        });

        if (hadSecureStepState) {
          resetCheckoutAttempt({
            remount: true,
            statusMessage: "Please review the error above and re-enter your card details.",
          });
          return;
        }

        checkoutAttemptInFlight = false;
        checkoutSubmitted = false;
        resumeCheckoutSubmit = false;
        setCheckoutProcessing(false);
        setCustomerStatus("Please correct the highlighted checkout fields.");
      });

    $(getCheckoutForm())
      .off("click.edgeNmiWarmup", '#place_order, button[name="woocommerce_checkout_place_order"]')
      .on(
        "click.edgeNmiWarmup",
        '#place_order, button[name="woocommerce_checkout_place_order"]',
        function () {
          if (!currentGatewaySelected()) return;
          if (checkoutAttemptInFlight || resumeCheckoutSubmit) return;

          ensureClientTraceId();
          setCustomerStatus("Step 1 of 3: Securing your card details...");
        }
      )
      .off("checkout_place_order_edge_nmi.edgeNmi")
      .on("checkout_place_order_edge_nmi.edgeNmi", handleCheckoutSubmit);
  }

  function checkoutContextKey() {
    return JSON.stringify([getCheckoutAmount(), getCheckoutContext().currency, readBilling()]);
  }

  function discardChangedPreparation() {
    if (!checkoutAttemptInFlight || checkoutSubmitted) return false;
    const containerChanged = mountedEl !== document.getElementById("edge-nmi-payment-component");
    if (!containerChanged && preparationContext === checkoutContextKey()) return false;
    resetCheckoutAttempt({ remount: true, statusMessage: "Checkout details changed. Please re-enter your card details." });
    return true;
  }

  function handleCheckoutSubmit() {
        if (!currentGatewaySelected()) return true;

        if (resumeCheckoutSubmit) {
          if (discardChangedPreparation()) return false;
          checkoutSubmitted = true;
          resumeCheckoutSubmit = false;
          // WooCommerce can rebuild the payment box between 3DS completion and
          // checkout serialization. Restore the in-memory authentication result
          // onto the live fields immediately before allowing the POST.
          setHidden("edge_nmi_payment_token", paymentToken);
          applyThreeDSAuthentication(threeDSAuthentication);
          applyThreeDSRequestEvidence();
          recordStage("checkout_submit_resumed");
          setCheckoutProcessing(true);
          return true;
        }

        if (checkoutAttemptInFlight) {
          recordStage("duplicate_submit_frontend_blocked");
          return false;
        }

        checkoutAttemptInFlight = true;
        preparationContext = checkoutContextKey();
        checkoutAttemptGeneration += 1;
        recordStage("checkout_submit_clicked");
        ensureClientTraceId();
        setCustomerStatus("Step 1 of 3: Securing your card details...");
        const tokenNow = getCurrentToken();
        if (!tokenNow) {
          // Tokenization can complete a moment after the click event.
          const configuredTokenWait = Number(window.EdgeNmi?.tokenWaitMs || 5000);
          const tokenWaitMs = Number.isFinite(configuredTokenWait)
            ? Math.min(15000, Math.max(5000, configuredTokenWait)) : 5000;
          waitingForToken = true;
          tokenWaitTimer = setTimeout(() => {
            waitingForToken = false;
            tokenWaitTimer = null;
            const retryToken = getCurrentToken();
            if (retryToken) {
              paymentToken = retryToken;
              setHidden("edge_nmi_payment_token", retryToken);
              checkoutAttemptInFlight = false;
              triggerCheckoutSubmit();
              return;
            }

            recordStage("token_missing_frontend");
            beacon("token_missing_frontend", "token was empty after submit");
            showWooError("Please complete your card details.");
          }, tokenWaitMs);
          return false;
        }
        paymentToken = tokenNow;
        setHidden("edge_nmi_payment_token", tokenNow);

        setCheckoutProcessing(true);
        if (window.EdgeNmi.threeDsEnabled === false && !isKountEnabled()) {
          checkoutSubmitted = true;
          return true;
        }

        const payload = {
          paymentToken,
          amount: getCheckoutAmount(),
          currency: getCheckoutContext().currency,
          ...readBilling(),
          challengeIndicator: "01",
        };
        captureThreeDSRequestEvidence(payload.amount, payload.currency);
        beginSecureCheckout(payload);
        return false;
  }

  function tick() {
    discardChangedPreparation();
    mountIfNeeded();
    bindBlockerOnce();
  }

  window.addEventListener("error", (event) => {
    const message = event?.message || "js error";
    const context = {
      ...collectBrowserContext(),
    };

    if (message.includes("postMessage") && message.includes("target origin")) {
      recordStage("postmessage_origin_mismatch", { active3DS: threeDSHandoffActive });
      beacon("postmessage_origin_mismatch", message, context);
      captureEmbeddedFrameContext("postmessage_origin_mismatch_frame_state");
      return;
    }

    beacon("window_error", message, context);
  });

  window.addEventListener("unhandledrejection", (event) => {
    beacon("unhandled_rejection", String(event?.reason || "promise rejection"), collectBrowserContext());
  });


  // The Blocks adapter owns React state and Store API submission. This engine
  // owns NMI tokenization and 3DS for both checkout surfaces.
  window.EdgeNmiCheckout = {
    mount(context) {
      blocksContext = context;
      window.EdgeNmi.currency = context.currency;
      tick();
    },
    update(context) {
      const changed = blocksContext && (
        blocksContext.amount !== context.amount ||
        JSON.stringify(blocksContext.billing) !== JSON.stringify(context.billing) ||
        blocksContext.currency !== context.currency ||
        blocksContext.active !== context.active
      );
      blocksContext = context;
      window.EdgeNmi.currency = context.currency;
      if (changed && !checkoutSubmitted) resetCheckoutAttempt({ remount: true, statusMessage: "Checkout details changed. Please re-enter your card details." });
    },
    prepare() {
      if (!blocksContext?.active) return Promise.reject(new Error("Select card payment before paying."));
      if (blocksPending) return Promise.reject(new Error("Payment is already being verified. Please wait."));
      return new Promise((resolve, reject) => {
        blocksPending = { resolve, reject };
        try {
          if (handleCheckoutSubmit() === true) finishBlocks();
        } catch (_error) {
          resetCheckoutAttempt({ remount: true, statusMessage: "Payment verification could not start. Please try again." });
        }
      });
    },
    reset() {
      resetCheckoutAttempt({ remount: true });
    },
    unmount() {
      resetCheckoutAttempt({ remount: true });
      blocksContext = null;
      mountedEl = null;
    },
  };

  document.addEventListener("DOMContentLoaded", tick);
  document.body.addEventListener("change", (event) => {
    if (event.target?.name === "payment_method") {
      if (!currentGatewaySelected()) resetCheckoutAttempt({ remount: true });
      tick();
    }
  });
  tick();
})();
