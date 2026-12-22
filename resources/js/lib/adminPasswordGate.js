// Gate for sensitive admin mutations that need a recent password
// confirmation (see RequireSensitiveAdminPassword on the server).
//
// The old flow let the mutation hit the server, which redirected to the
// confirm-password page and dropped the original POST/PUT/DELETE, so the
// admin had to repeat the whole operation after confirming. This gate
// instead holds the Inertia visit before it is sent, prompts for the
// password in place, and replays the exact same visit once after a
// successful confirmation. The server middleware stays as the backstop:
// if a visit still gets a 423 (confirmation expired mid-flight), the same
// prompt-and-replay happens from the invalid response.

const MUTATING_METHODS = new Set(['post', 'put', 'patch', 'delete']);

export function isAdminMutationVisit(visit) {
    if (!visit || !MUTATING_METHODS.has(String(visit.method ?? '').toLowerCase())) {
        return false;
    }

    try {
        const url = visit.url instanceof URL
            ? visit.url
            : new URL(String(visit.url), 'http://localhost');
        return url.pathname === '/admin' || url.pathname.startsWith('/admin/');
    } catch {
        return false;
    }
}

/**
 * @param {object} deps
 * @param {(url: string, options: object) => void} deps.visit  Inertia router.visit
 * @param {(password: string) => Promise<{confirmed_until: number|null}>} deps.confirmPassword
 * @param {() => void} deps.onPrompt   show the password modal
 * @param {() => void} deps.onClose    hide the password modal
 * @param {() => number} [deps.nowSeconds]
 */
export function createAdminPasswordGate({ visit, confirmPassword, onPrompt, onClose, nowSeconds }) {
    const now = nowSeconds ?? (() => Math.floor(Date.now() / 1000));

    let required = false;
    let confirmedUntil = null;
    let pendingVisit = null;
    let pendingAction = null;
    let lastVisit = null;
    let bypassNext = false;
    let confirming = false;

    const confirmationValid = () => confirmedUntil !== null && now() <= confirmedUntil;

    function sync(state) {
        required = Boolean(state?.required);
        if (state?.confirmed_until) {
            confirmedUntil = state.confirmed_until;
        }
    }

    function hold(visitToHold) {
        if (!pendingVisit) {
            pendingVisit = visitToHold;
        }
        onPrompt();
    }

    // Returns false when the visit must be cancelled (held for confirmation).
    function handleBefore(visitToCheck) {
        if (bypassNext) {
            bypassNext = false;
            return true;
        }

        if (!isAdminMutationVisit(visitToCheck)) {
            return true;
        }

        lastVisit = visitToCheck;

        if (required && !confirmationValid()) {
            hold(visitToCheck);
            return false;
        }

        return true;
    }

    // Server backstop: a 423 means the confirmation was missing/expired.
    // Returns true when handled (prompt shown, default invalid UI suppressed).
    function handleInvalid(response) {
        if (response?.status !== 423 || !isAdminMutationVisit(lastVisit)) {
            return false;
        }

        required = true;
        confirmedUntil = null;
        hold(lastVisit);
        return true;
    }

    // For non-Inertia admin mutations (axios) that already hit the server
    // and got a 423: the operation was not executed, so replaying the exact
    // request once after confirmation is safe and resolves the caller.
    function holdAction(run) {
        return new Promise((resolve, reject) => {
            pendingAction = { run, resolve, reject };
            onPrompt();
        });
    }

    async function confirm(password) {
        if (confirming) {
            return;
        }
        confirming = true;

        try {
            const result = await confirmPassword(password);
            confirmedUntil = result?.confirmed_until ?? null;
            onClose();

            const replay = pendingVisit;
            const action = pendingAction;
            pendingVisit = null;
            pendingAction = null;
            lastVisit = null;

            if (replay) {
                // Replay the original operation exactly once, with its
                // original data and callbacks. It was never sent before
                // confirmation, so this cannot double-execute.
                bypassNext = true;
                const { url, ...options } = replay;
                visit(String(url), options);
            }

            if (action) {
                action.run().then(action.resolve, action.reject);
            }
        } finally {
            confirming = false;
        }
    }

    function cancel() {
        const action = pendingAction;
        pendingVisit = null;
        pendingAction = null;
        lastVisit = null;
        onClose();
        action?.reject(new Error('password-confirmation-cancelled'));
    }

    return {
        sync,
        handleBefore,
        handleInvalid,
        holdAction,
        confirm,
        cancel,
        get pending() {
            return pendingVisit !== null || pendingAction !== null;
        },
    };
}
