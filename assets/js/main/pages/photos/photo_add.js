import {Bulma} from 'cover-style-system/src/js';

// How many photos are uploaded at the same time
const CONCURRENT_UPLOADS = 3;

// How many photos to request upload URLs for at once
const SIGN_BATCH_SIZE = 50;

/**
 * Uploads photos straight from the browser to the object storage:
 * 1. ask the website for presigned upload URLs,
 * 2. PUT each photo to its URL,
 * 3. tell the website the photo is there, so it is added to the book,
 * 4. tell the website we're done, so it can run face detection.
 */
class AddPhotosAdmin {
    static parseDocument(context) {
        const elements = context.querySelectorAll('.add-photos');

        Bulma.each(elements, element => {
            new AddPhotosAdmin({
                element: element,
                signUrl: element.dataset.signUrl,
                completeUrl: element.dataset.completeUrl,
                finishUrl: element.dataset.finishUrl,
                csrfToken: element.dataset.csrfToken,
                acceptedTypes: element.dataset.acceptedTypes.split(','),
                maxSize: parseInt(element.dataset.maxSize, 10),
            });
        });
    }

    constructor(options) {
        this.element = options.element;
        this.signUrl = options.signUrl;
        this.completeUrl = options.completeUrl;
        this.finishUrl = options.finishUrl;
        this.csrfToken = options.csrfToken;
        this.acceptedTypes = options.acceptedTypes;
        this.maxSize = options.maxSize;

        this.items = [];
        this.uploading = false;

        this.photoSelector = this.element.querySelector('#photo-selector tbody');
        this.photoTemplate = this.element.querySelector('#photo-template');
        this.errors = this.element.querySelector('#upload-errors');
        this.submitButton = this.element.querySelector('#upload-submit');
        this.messages = this.element.querySelector('#status-messages').dataset;

        this.initInput();
        this.initDropzone();

        this.submitButton.addEventListener('click', this.upload.bind(this));
        window.addEventListener('beforeunload', this.handleBeforeUnload.bind(this));
    }

    initInput() {
        this.input = this.element.querySelector('#upload-dropzone input[type=file]');
        this.input.addEventListener('change', () => {
            this.addFiles(this.input.files);
            this.input.value = '';
        });
    }

    initDropzone() {
        const dropzone = this.element.querySelector('#upload-dropzone');

        dropzone.addEventListener('dragover', event => {
            event.preventDefault();
            dropzone.classList.add('is-dragover');
        });

        dropzone.addEventListener('dragleave', () => dropzone.classList.remove('is-dragover'));

        dropzone.addEventListener('drop', event => {
            event.preventDefault();
            dropzone.classList.remove('is-dragover');
            this.addFiles(event.dataTransfer.files);
        });
    }

    addFiles(files) {
        if (this.uploading)
            return;

        for (const file of files) {
            if (!this.acceptedTypes.includes(file.type)) {
                this.showError(`${file.name}: not a JPEG, PNG or GIF image.`);
                continue;
            }

            if (file.size > this.maxSize) {
                this.showError(`${file.name}: larger than ${Math.round(this.maxSize / 1024 / 1024)} MB.`);
                continue;
            }

            // Skip duplicates (same file selected twice)
            if (this.items.some(item => item.file.name === file.name && item.file.size === file.size))
                continue;

            this.addItem(file);
        }

        this.updateSubmitButton();
    }

    addItem(file) {
        const fragment = this.photoTemplate.content.cloneNode(true);
        const row = fragment.firstElementChild;

        const item = {
            file: file,
            row: row,
            status: 'waiting',
            thumbnailUrl: URL.createObjectURL(file),
        };

        row.querySelector('.thumbnail img').src = item.thumbnailUrl;

        const filename = row.querySelector('.filename');
        filename.append(document.createTextNode(file.name));
        filename.title = file.name;

        row.querySelector('.remove-control .delete').addEventListener('click', () => this.removeItem(item));

        this.setStatus(item, 'waiting');
        this.items.push(item);
        this.photoSelector.append(row);
    }

    removeItem(item) {
        if (item.status !== 'waiting' && item.status !== 'failed')
            return;

        URL.revokeObjectURL(item.thumbnailUrl);
        item.row.remove();
        this.items = this.items.filter(other => other !== item);
        this.updateSubmitButton();
    }

    setStatus(item, status, message = null, progress = null) {
        item.status = status;
        item.row.dataset.status = status;

        const progressElement = item.row.querySelector('progress');
        progressElement.hidden = status !== 'uploading';
        if (progress !== null)
            progressElement.value = progress;

        const text = item.row.querySelector('.status-text');
        text.textContent = message || this.messages[status];
        text.classList.toggle('has-text-danger', status === 'failed');
        text.classList.toggle('has-text-success', status === 'done');

        // Photos can only be removed or retitled before they are uploaded
        const editable = status === 'waiting' || status === 'failed';
        item.row.querySelector('.remove-control .delete').hidden = !editable;
        item.row.querySelector('.description input').disabled = !editable && status !== 'uploading';
    }

    updateSubmitButton() {
        const pending = this.items.filter(item => item.status === 'waiting' || item.status === 'failed');
        this.submitButton.disabled = this.uploading || pending.length === 0;
        this.submitButton.classList.toggle('is-loading', this.uploading);
    }

    showError(message) {
        const notification = document.createElement('p');
        notification.classList.add('notification', 'is-danger');

        const button = document.createElement('button');
        button.classList.add('delete');
        button.addEventListener('click', () => notification.remove());

        notification.append(button, document.createTextNode(message));
        this.errors.append(notification);
    }

    async request(url, data) {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-Token': this.csrfToken,
            },
            body: JSON.stringify(data),
        });

        let body = null;
        try {
            body = await response.json();
        } catch (e) {
            // Non-JSON error page
        }

        if (!response.ok)
            throw new Error((body && body.error) || `Request failed (${response.status})`);

        return body;
    }

    async upload() {
        const queue = this.items.filter(item => item.status === 'waiting' || item.status === 'failed');

        if (queue.length === 0)
            return;

        this.uploading = true;
        this.updateSubmitButton();

        try {
            // Get upload URLs in batches
            for (let i = 0; i < queue.length; i += SIGN_BATCH_SIZE) {
                const batch = queue.slice(i, i + SIGN_BATCH_SIZE);
                const result = await this.request(this.signUrl, {
                    files: batch.map(item => ({name: item.file.name, type: item.file.type, size: item.file.size})),
                });

                batch.forEach((item, index) => {
                    const upload = result.uploads[index];
                    if (upload.error)
                        this.setStatus(item, 'failed', upload.error);
                    else
                        item.upload = upload;
                });
            }

            // Upload with a few workers in parallel
            const work = queue.filter(item => item.upload && item.status !== 'failed');
            const worker = async () => {
                let item;
                while ((item = work.shift()))
                    await this.uploadItem(item);
            };
            await Promise.all(Array.from({length: CONCURRENT_UPLOADS}, worker));

            const anyDone = this.items.some(item => item.status === 'done');
            const anyFailed = this.items.some(item => item.status === 'failed');

            if (anyDone) {
                const result = await this.request(this.finishUrl, {});

                // Only leave the page when everything went well
                if (!anyFailed) {
                    this.uploading = false;
                    window.location.href = result.redirect;
                    return;
                }
            }
        } catch (error) {
            this.showError(error.message);
        }

        this.uploading = false;
        this.updateSubmitButton();
    }

    async uploadItem(item) {
        try {
            this.setStatus(item, 'uploading', null, 0);
            await this.putFile(item);

            this.setStatus(item, 'processing');
            await this.request(this.completeUrl, {
                key: item.upload.key,
                description: item.row.querySelector('.description input').value,
            });

            this.setStatus(item, 'done');
        } catch (error) {
            // Get a new upload URL when retrying
            item.upload = null;
            this.setStatus(item, 'failed', error.message);
        }
    }

    putFile(item) {
        // XMLHttpRequest instead of fetch, because fetch has no upload progress
        return new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            xhr.open('PUT', item.upload.url);
            xhr.setRequestHeader('Content-Type', item.upload.content_type);

            xhr.upload.addEventListener('progress', event => {
                if (event.lengthComputable)
                    this.setStatus(item, 'uploading', null, Math.round(100 * event.loaded / event.total));
            });

            xhr.addEventListener('load', () => {
                if (xhr.status >= 200 && xhr.status < 300)
                    resolve();
                else
                    reject(new Error(`Upload failed (${xhr.status})`));
            });

            xhr.addEventListener('error', () => reject(new Error('Upload failed. Is the storage reachable?')));
            xhr.send(item.file);
        });
    }

    handleBeforeUnload(event) {
        if (this.uploading) {
            event.preventDefault();
            event.returnValue = this.messages.leave;
            return this.messages.leave;
        }
    }
}

AddPhotosAdmin.parseDocument(document);

export default AddPhotosAdmin;
