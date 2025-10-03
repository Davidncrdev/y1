document.addEventListener('DOMContentLoaded', function() {
    const form = document.getElementById('downloadForm');
    const loading = document.getElementById('loading');
    
    form.addEventListener('submit', function(e) {
        e.preventDefault();
        
        const url = document.getElementById('url').value;
        const quality = document.getElementById('quality').value;
        
        // Mostrar loading
        form.classList.add('hidden');
        loading.classList.remove('hidden');
        
        // Enviar datos via AJAX
        fetch('download.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
            },
            body: `url=${encodeURIComponent(url)}&quality=${encodeURIComponent(quality)}`
        })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                // Crear enlace de descarga automática
                const downloadLink = document.createElement('a');
                downloadLink.href = data.download_url;
                downloadLink.download = data.filename;
                document.body.appendChild(downloadLink);
                downloadLink.click();
                document.body.removeChild(downloadLink);
                
                alert(`Descarga completada: ${data.title}`);
            } else {
                alert('Error: ' + data.error);
            }
        })
        .catch(error => {
            console.error('Error:', error);
            alert('Error en la conexión');
        })
        .finally(() => {
            // Ocultar loading y mostrar formulario
            loading.classList.add('hidden');
            form.classList.remove('hidden');
            form.reset();
        });
    });
});