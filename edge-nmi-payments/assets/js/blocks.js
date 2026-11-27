/* global wp, wc */
(function () {
  const { createElement: h, useEffect, useRef } = wp.element;
  const { decodeEntities } = wp.htmlEntities;
  const settings = wc.wcSettings.getSetting('edge_nmi_data', {});
  const fields = [
    'nonce', 'payment_token', 'client_trace', 'eci', 'cavv', 'xid',
    'cardholder_auth', 'ds_id', '3ds_version', '3ds_request_amount',
    '3ds_request_currency', 'transaction_session_id', 'attempt_timeline',
  ];

  function contextFromProps(props) {
    const address = props.billing.billingAddress || {};
    const currency = props.billing.currency;
    return {
      active: props.activePaymentMethod === 'edge_nmi',
      amount: (Number(props.billing.cartTotal.value) / (10 ** currency.minorUnit)).toFixed(currency.minorUnit),
      currency: currency.code,
      decimals: currency.minorUnit,
      billing: {
        firstName: address.first_name || '', lastName: address.last_name || '',
        email: address.email || '', phone: address.phone || '',
        address1: address.address_1 || '', address2: address.address_2 || '',
        city: address.city || '', postalCode: address.postcode || '', country: address.country || '',
      },
    };
  }

  function Content(props) {
    const latest = useRef(props);
    latest.current = props;
    const { onPaymentSetup, onCheckoutFail } = props.eventRegistration;
    const { SUCCESS, ERROR } = props.emitResponse.responseTypes;

    useEffect(() => {
      window.EdgeNmiCheckout.mount(contextFromProps(latest.current));
      return () => window.EdgeNmiCheckout.unmount();
    }, []);

    // Amount/address changes invalidate authentication obtained for earlier data.
    const context = contextFromProps(props);
    const contextKey = JSON.stringify(context);
    useEffect(() => {
      window.EdgeNmiCheckout.update(context);
    }, [contextKey]);

    useEffect(() => {
      const unsubscribe = onPaymentSetup(async () => {
        if (latest.current.activePaymentMethod !== 'edge_nmi') return;
        try {
          const paymentMethodData = await window.EdgeNmiCheckout.prepare();
          return { type: SUCCESS, meta: { paymentMethodData } };
        } catch (error) {
          return { type: ERROR, message: error.message };
        }
      });
      const unsubscribeFailure = onCheckoutFail(() => {
        window.EdgeNmiCheckout.reset();
      });
      return () => { unsubscribe(); unsubscribeFailure(); };
    }, [onPaymentSetup, onCheckoutFail, SUCCESS, ERROR]);

    return h('div', { 'data-edge-nmi-blocks': true },
      h('p', null, decodeEntities(settings.description || '')),
      h('div', { id: 'edge-nmi-card-entry' }, h('div', { id: 'edge-nmi-payment-component' })),
      h('div', { id: 'edge-nmi-threeds' }),
      h('p', { id: 'edge-nmi-customer-status', role: 'status', 'aria-live': 'polite' }),
      ...fields.map((field) => h('input', {
        key: field, type: 'hidden', id: 'edge_nmi_' + field, name: 'edge_nmi_' + field,
        defaultValue: field === 'nonce' ? window.EdgeNmi.checkoutNonce : '',
      })),
    );
  }

  wc.wcBlocksRegistry.registerPaymentMethod({
    name: 'edge_nmi', paymentMethodId: 'edge_nmi',
    label: h('span', null, decodeEntities(settings.title || 'Card (edge+)')),
    ariaLabel: decodeEntities(settings.title || 'Card (edge+)'),
    content: h(Content), edit: h('p', null, decodeEntities(settings.description || 'Pay securely by card.')),
    canMakePayment: () => Boolean(window.EdgeNmi?.tokenizationKey),
    supports: { features: settings.supports || ['products'] },
  });
})();
