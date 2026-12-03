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

if (commit) {
  for (const checkbox of form.querySelectorAll('#finance-duplicates input[type="checkbox"]')) {
    checkbox.addEventListener("change", () => {
      commit.disabled = Array.from(form.querySelectorAll('#finance-duplicates input[type="checkbox"]')).some(
        (input) => input.checked !== input.defaultChecked,
      );
    });
  }
}
