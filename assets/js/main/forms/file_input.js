import {Bulma} from 'cover-style-system/src/js';

/**
 * Shows the name of the chosen file(s) in Bulma file inputs with a name
 * (`.file.has-name`).
 */
class FileInput {
    static parseDocument(context) {
        const elements = context.querySelectorAll('.file.has-name .file-input');
        Bulma.each(elements, element => new FileInput(element));
    }

    constructor(element) {
        this.element = element;
        this.nameElement = element.closest('.file').querySelector('.file-name');
        this.placeholder = this.nameElement ? this.nameElement.textContent.trim() : '';
        this.element.addEventListener('change', this.handleChange.bind(this));
    }

    handleChange() {
        if (!this.nameElement)
            return;

        const names = Array.from(this.element.files).map(file => file.name);
        this.nameElement.textContent = names.length ? names.join(', ') : this.placeholder;
    }
}

FileInput.parseDocument(document);
document.addEventListener('partial-content-loaded', event => FileInput.parseDocument(event.detail));

export default FileInput;
