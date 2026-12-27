const form = document.getElementById("finance-import-form");
const commit = document.querySelector('button[value="commit"]');

form?.addEventListener("formdata", ({ formData }) => {
  for (const field of ["family", "fund", "fundName", "include"]) {
    const choices = {};
    for (const [name, value] of Array.from(formData)) {
      const match = name.match(/^([a-zA-Z]+)\[(\d+)\]$/);
      if (match?.[1] === field) {
        choices[match[2]] = value;
        formData.delete(name);
      }
    }
    if (Object.keys(choices).length > 0) {
      formData.set(field + "Choices", JSON.stringify(choices));
    }
  }
});

const file = document.getElementById("finance-import-file");
if (file) {
  const dropzone = document.getElementById("dropzone");
  const fileName = document.getElementById("finance-file-name");
  for (const type of ["dragenter", "dragleave", "drop"]) {
    file.addEventListener(type, () => dropzone.classList.toggle("dragover", type === "dragenter"));
  }
  const tooLarge = document.getElementById("finance-file-too-large");
  const required = file.required;
  file.addEventListener("change", () => {
    const over = file.files.length > 0 && file.files[0].size > Number(file.dataset.maxBytes);
    tooLarge.classList.toggle("d-none", !over);
    // A rejected replacement must not continue with the file already uploaded.
    file.required = required || over;
    if (over) file.value = "";
    if (file.files.length === 0) return;
    fileName.textContent = file.files[0].name;
    dropzone.classList.add("has-file");
  });
}

if (commit) {
  for (const checkbox of form.querySelectorAll('#finance-duplicates input[type="checkbox"]')) {
    checkbox.addEventListener("change", () => {
      commit.disabled = Array.from(form.querySelectorAll('#finance-duplicates input[type="checkbox"]')).some(
        (input) => input.checked !== input.defaultChecked,
      );
    });
  }
}
