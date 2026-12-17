(() => {
    const sampleWidth = 800;
    const sampleHeight = 500;
    const jobs = new WeakMap();
    const inputs = [...document.querySelectorAll('input[type="file"][name="sample_image"]')];

    function setStatus(input, message, isError = false) {
        const status = input.parentElement.querySelector('.sample-upload-status');
        if (status) {
            status.textContent = message;
            status.classList.toggle('error', isError);
        }
    }

    function resizeImage(file) {
        return new Promise((resolve, reject) => {
            const url = URL.createObjectURL(file);
            const image = new Image();

            image.onload = () => {
                const canvas = document.createElement('canvas');
                canvas.width = sampleWidth;
                canvas.height = sampleHeight;
                const context = canvas.getContext('2d');
                if (!context) {
                    URL.revokeObjectURL(url);
                    reject(new Error('This browser could not prepare the sample image.'));
                    return;
                }

                // Draw to the standard frame directly: this may stretch, but never crops.
                context.drawImage(image, 0, 0, sampleWidth, sampleHeight);
                URL.revokeObjectURL(url);
                canvas.toBlob((blob) => {
                    if (!blob) {
                        reject(new Error('This browser could not prepare the sample image.'));
                        return;
                    }
                    resolve(new File([blob], `${file.name.replace(/\.[^.]+$/, '')}-800x500.jpg`, {
                        type: 'image/jpeg',
                        lastModified: Date.now(),
                    }));
                }, 'image/jpeg', 0.9);
            };

            image.onerror = () => {
                URL.revokeObjectURL(url);
                reject(new Error('That file could not be read as an image.'));
            };
            image.src = url;
        });
    }

    inputs.forEach((input) => {
        input.addEventListener('change', () => {
            const sourceFile = input.files?.[0];
            if (!sourceFile) {
                input.dataset.standardized = '';
                setStatus(input, '');
                jobs.delete(input);
                return;
            }

            input.dataset.standardized = 'false';
            setStatus(input, 'Preparing 800 × 500 px sample…');
            const job = resizeImage(sourceFile).then((standardFile) => {
                const transfer = new DataTransfer();
                transfer.items.add(standardFile);
                input.files = transfer.files;
                input.dataset.standardized = 'true';
                setStatus(input, 'Ready: 800 × 500 px');
            }).catch((error) => {
                setStatus(input, error.message, true);
                throw error;
            });
            jobs.set(input, job);
        });
    });

    const forms = new Set(inputs.map((input) => input.form).filter(Boolean));
    forms.forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (form.dataset.submitAfterResize === 'true') {
                delete form.dataset.submitAfterResize;
                return;
            }

            const selectedInputs = inputs.filter((input) => input.form === form && input.files?.length);
            const pendingInputs = selectedInputs.filter((input) => input.dataset.standardized !== 'true');
            if (!pendingInputs.length) {
                return;
            }

            event.preventDefault();
            if (form.dataset.waitingForResize === 'true') {
                return;
            }
            form.dataset.waitingForResize = 'true';
            const submitter = event.submitter;
            Promise.all(pendingInputs.map((input) => jobs.get(input) ?? Promise.reject(new Error('Please choose the image again.'))))
                .then(() => {
                    if (selectedInputs.some((input) => input.files?.length && input.dataset.standardized !== 'true')) {
                        throw new Error('Please wait for the sample image to finish preparing.');
                    }
                    delete form.dataset.waitingForResize;
                    form.dataset.submitAfterResize = 'true';
                    if (submitter) {
                        form.requestSubmit(submitter);
                    } else {
                        form.requestSubmit();
                    }
                })
                .catch(() => {
                    delete form.dataset.waitingForResize;
                });
        });
    });
})();
