export const compressImage = (file, maxWidth = 1000, quality = 0.75) =>
    new Promise((resolve) => {
        if (!file || !file.type?.startsWith("image/")) {
            return resolve(file);
        }

        const img = new Image();
        const objectUrl = URL.createObjectURL(file);
        img.src = objectUrl;

        img.onload = () => {
            URL.revokeObjectURL(objectUrl);
            const scale = Math.min(1, maxWidth / img.width);
            const canvas = document.createElement("canvas");
            canvas.width = Math.round(img.width * scale);
            canvas.height = Math.round(img.height * scale);

            const ctx = canvas.getContext("2d");
            ctx.drawImage(img, 0, 0, canvas.width, canvas.height);

            canvas.toBlob(
                (blob) => {
                    if (!blob) return resolve(file);
                    const newName = file.name.replace(/\.\w+$/, ".jpg");
                    resolve(new File([blob], newName, { type: "image/jpeg" }));
                },
                "image/jpeg",
                quality,
            );
        };

        img.onerror = () => {
            URL.revokeObjectURL(objectUrl);
            resolve(file);
        };
    });
