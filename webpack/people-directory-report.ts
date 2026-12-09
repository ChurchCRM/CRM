/** "Mailing Address if Different" prints beneath the primary address, so it follows "Primary Address". */
const primary = document.getElementById("bDirAddress") as HTMLInputElement | null;
const mailing = document.getElementById("bDirMailingAddress") as HTMLInputElement | null;

if (primary && mailing) {
  const sync = (): void => {
    mailing.disabled = !primary.checked;
    if (!primary.checked) {
      mailing.checked = false;
    }
  };
  primary.addEventListener("change", sync);
  sync();
}

export {};
