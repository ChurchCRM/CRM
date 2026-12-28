/**
 * Staff passkeys on `/session/begin` and `/account/2fa`.
 *
 * The sign-in page offers a button and the browser's passkey autofill.
 * The account page adds and removes passkeys after a recent sign-in or a
 * password. Binary fields travel as base64url. Strings shown to the person
 * come from the page, already translated.
 */

interface CredentialDescriptorJSON {
  id: string;
  type: PublicKeyCredentialType;
  transports?: AuthenticatorTransport[];
}

interface CreationOptionsJSON
  extends Omit<PublicKeyCredentialCreationOptions, "challenge" | "user" | "excludeCredentials"> {
  challenge: string;
  user: { id: string; name: string; displayName: string };
  excludeCredentials?: CredentialDescriptorJSON[];
}

interface RequestOptionsJSON extends Omit<PublicKeyCredentialRequestOptions, "challenge" | "allowCredentials"> {
  challenge: string;
  allowCredentials?: CredentialDescriptorJSON[];
}

interface OptionsAnswer<T> {
  publicKey?: T;
  message?: string;
}

const AUTOFILL_RENEW_MS = 9 * 60 * 1000;

function fromBase64Url(value: string): ArrayBuffer {
  const base64 = value.replace(/-/g, "+").replace(/_/g, "/");
  const binary = atob(base64.padEnd(base64.length + ((4 - (base64.length % 4)) % 4), "="));
  const bytes = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i++) {
    bytes[i] = binary.charCodeAt(i);
  }
  return bytes.buffer;
}

function toBase64Url(buffer: ArrayBuffer): string {
  let binary = "";
  for (const byte of new Uint8Array(buffer)) {
    binary += String.fromCharCode(byte);
  }
  return btoa(binary).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, "");
}

function descriptors(list: CredentialDescriptorJSON[] | undefined): PublicKeyCredentialDescriptor[] {
  return (list ?? []).map((item) => ({ ...item, id: fromBase64Url(item.id) }));
}

function supportsPasskeys(): boolean {
  return typeof PublicKeyCredential === "function" && typeof navigator.credentials?.create === "function";
}

async function postJSON<T>(
  url: string,
  body: unknown,
  csrf: string,
  method = "POST",
): Promise<{ ok: boolean; data: T }> {
  const response = await fetch(url, {
    method,
    headers: {
      "Content-Type": "application/json",
      Accept: "application/json",
      "X-CSRF-Token": csrf,
      "X-Requested-With": "XMLHttpRequest",
    },
    body: method === "GET" ? undefined : JSON.stringify(body ?? {}),
  });
  const data = (await response.json().catch(() => ({}))) as T;
  return { ok: response.ok, data };
}

function showError(container: HTMLElement, message: string): void {
  const target = container.querySelector<HTMLElement>("[data-passkey-error]");
  if (target) {
    target.textContent = message;
  }
}

function submitAssertion(credential: PublicKeyCredential): void {
  const form = document.getElementById("staffPasskeyForm") as HTMLFormElement | null;
  if (!form) {
    return;
  }
  const response = credential.response as AuthenticatorAssertionResponse;
  const values: Record<string, string> = {
    credentialId: toBase64Url(credential.rawId),
    clientDataJSON: toBase64Url(response.clientDataJSON),
    authenticatorData: toBase64Url(response.authenticatorData),
    signature: toBase64Url(response.signature),
    userHandle: response.userHandle ? toBase64Url(response.userHandle) : "",
  };
  for (const [name, value] of Object.entries(values)) {
    const input = form.querySelector<HTMLInputElement>(`input[name="${name}"]`);
    if (input) {
      input.value = value;
    }
  }
  form.submit();
}

function wireSignIn(container: HTMLElement): void {
  if (!supportsPasskeys() || typeof navigator.credentials?.get !== "function") {
    return;
  }
  container.hidden = false;
  const optionsUrl = container.dataset.optionsUrl ?? "";
  const button = document.getElementById("staffPasskeySignInButton") as HTMLButtonElement | null;
  let pending: AbortController | null = null;
  let renewTimer: number | undefined;
  let left = false;

  const stop = (): void => {
    left = true;
    pending?.abort();
    window.clearTimeout(renewTimer);
  };

  const ask = async (autofill: boolean): Promise<void> => {
    if (left) {
      return;
    }
    pending?.abort();
    window.clearTimeout(renewTimer);
    const controller = new AbortController();
    pending = controller;

    let options: { ok: boolean; data: OptionsAnswer<RequestOptionsJSON> };
    try {
      options = await postJSON<OptionsAnswer<RequestOptionsJSON>>(optionsUrl, {}, "");
    } catch {
      if (!autofill) {
        showError(container, container.dataset.msgUnavailable || "");
      }
      return;
    }
    const json = options.data.publicKey;
    if (left || controller.signal.aborted) {
      return;
    }
    if (!options.ok || !json) {
      if (!autofill) {
        showError(container, options.data.message || container.dataset.msgUnavailable || "");
      }
      return;
    }
    if (autofill) {
      renewTimer = window.setTimeout(() => void ask(true), AUTOFILL_RENEW_MS);
    }
    try {
      const credential = await navigator.credentials.get({
        publicKey: {
          ...json,
          challenge: fromBase64Url(json.challenge),
          allowCredentials: descriptors(json.allowCredentials),
        },
        signal: controller.signal,
        ...(autofill ? { mediation: "conditional" as CredentialMediationRequirement } : {}),
      });
      if (credential instanceof PublicKeyCredential) {
        window.clearTimeout(renewTimer);
        submitAssertion(credential);
      }
    } catch {
      if (controller.signal.aborted) {
        return;
      }
      if (!autofill) {
        showError(container, container.dataset.msgUnused || "");
        void startAutofill();
      }
    }
  };

  const startAutofill = async (): Promise<void> => {
    if (left) {
      return;
    }
    const available =
      typeof PublicKeyCredential.isConditionalMediationAvailable === "function" &&
      (await PublicKeyCredential.isConditionalMediationAvailable().catch(() => false));
    if (available && !left) {
      await ask(true);
    }
  };

  button?.addEventListener("click", () => {
    showError(container, "");
    void ask(false);
  });
  document.querySelector('form[name="LoginForm"]')?.addEventListener("submit", stop);
  window.addEventListener("pagehide", stop);
  window.addEventListener("pageshow", (event: PageTransitionEvent) => {
    if (!event.persisted || container.hasAttribute("data-no-autofill")) {
      return;
    }
    left = false;
    void startAutofill();
  });
  // A failed ceremony re-renders this page. Starting autofill again would submit immediately and loop.
  if (!container.hasAttribute("data-no-autofill")) {
    void startAutofill();
  }
}

async function confirmPassword(container: HTMLElement): Promise<boolean> {
  if (container.dataset.needsPassword !== "1") {
    return true;
  }
  const input = container.querySelector<HTMLInputElement>("#staffPasskeyPassword");
  const password = input?.value ?? "";
  if (password === "") {
    showError(container, container.dataset.msgPassword || "");
    return false;
  }
  const confirmed = await postJSON<{ message?: string }>(
    container.dataset.confirmUrl ?? "",
    { password },
    container.dataset.csrfToken ?? "",
  );
  if (!confirmed.ok) {
    showError(container, confirmed.data.message || container.dataset.msgPassword || "");
    return false;
  }
  container.dataset.needsPassword = "0";
  container.querySelector<HTMLElement>("[data-passkey-confirm]")?.setAttribute("hidden", "");
  return true;
}

async function addPasskey(container: HTMLElement, button: HTMLButtonElement): Promise<void> {
  const controller = new AbortController();
  const onLeave = (): void => controller.abort();
  window.addEventListener("pagehide", onLeave);
  showError(container, "");
  button.disabled = true;
  try {
    if (!(await confirmPassword(container))) {
      return;
    }
    const options = await postJSON<OptionsAnswer<CreationOptionsJSON>>(
      container.dataset.optionsUrl ?? "",
      {},
      container.dataset.csrfToken ?? "",
    );
    if (controller.signal.aborted) {
      return;
    }
    const json = options.data.publicKey;
    if (!options.ok || !json) {
      showError(container, options.data.message || container.dataset.msgAddFail || "");
      return;
    }
    let credential: Credential | null;
    try {
      credential = await navigator.credentials.create({
        publicKey: {
          ...json,
          challenge: fromBase64Url(json.challenge),
          user: { ...json.user, id: fromBase64Url(json.user.id) },
          excludeCredentials: descriptors(json.excludeCredentials),
        },
        signal: controller.signal,
      });
    } catch (error) {
      if (controller.signal.aborted) {
        return;
      }
      const name = error instanceof DOMException ? error.name : "";
      if (name === "InvalidStateError") {
        showError(container, container.dataset.msgExists || "");
      } else if (name === "NotAllowedError" || name === "AbortError") {
        showError(container, container.dataset.msgNone || "");
      } else {
        showError(container, container.dataset.msgAddFail || "");
      }
      return;
    }
    if (!(credential instanceof PublicKeyCredential)) {
      showError(container, container.dataset.msgNone || "");
      return;
    }
    const response = credential.response as AuthenticatorAttestationResponse;
    const saved = await postJSON<{ message?: string }>(
      container.dataset.addUrl ?? "",
      {
        clientDataJSON: toBase64Url(response.clientDataJSON),
        attestationObject: toBase64Url(response.attestationObject),
        transports: typeof response.getTransports === "function" ? response.getTransports() : [],
      },
      container.dataset.csrfToken ?? "",
    );
    if (!saved.ok) {
      showError(container, saved.data.message || container.dataset.msgAddFail || "");
      return;
    }
    window.location.reload();
  } catch {
    if (!controller.signal.aborted) {
      showError(container, container.dataset.msgAddFail || "");
    }
  } finally {
    window.removeEventListener("pagehide", onLeave);
    if (!controller.signal.aborted) {
      button.disabled = false;
    }
  }
}

function wireManage(container: HTMLElement): void {
  if (container.dataset.passkeyBound) {
    return;
  }
  container.dataset.passkeyBound = "1";
  const button = container.querySelector<HTMLButtonElement>("[data-passkey-create]");
  if (button) {
    if (!supportsPasskeys()) {
      button.disabled = true;
      showError(container, container.dataset.msgBrowser || "");
    } else {
      button.addEventListener("click", () => {
        void addPasskey(container, button);
      });
    }
  }
  container.querySelector("[data-passkey-confirm]")?.addEventListener("submit", (event) => {
    event.preventDefault();
    void confirmPassword(container);
  });
  for (const remove of container.querySelectorAll<HTMLButtonElement>("[data-passkey-remove]")) {
    remove.addEventListener("click", () => {
      void (async () => {
        showError(container, "");
        if (!(await confirmPassword(container))) {
          return;
        }
        const removed = await postJSON<{ message?: string }>(
          remove.dataset.removeUrl ?? "",
          {},
          container.dataset.csrfToken ?? "",
          "DELETE",
        );
        if (!removed.ok) {
          showError(container, removed.data.message || container.dataset.msgPassword || "");
          return;
        }
        window.location.reload();
      })();
    });
  }
}

document.addEventListener("DOMContentLoaded", () => {
  const signIn = document.querySelector<HTMLElement>("[data-passkey-sign-in]");
  if (signIn) {
    wireSignIn(signIn);
  }
  const manage = document.querySelector<HTMLElement>("[data-passkey-manage]");
  if (manage) {
    wireManage(manage);
  }
});
