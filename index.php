<?php
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['new_watermark'])) {
    $uploadDir = __DIR__ . '/watermarks/';
    $fileName = basename($_FILES['new_watermark']['name']);
    $targetPath = $uploadDir . $fileName;
    
    $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    $allowed = ['png', 'jpg', 'jpeg', 'gif'];
    
    if (!in_array($ext, $allowed)) {
        echo json_encode(['success' => false, 'message' => 'Разрешены только PNG, JPG, JPEG, GIF']);
        exit;
    }
    

    if (!getimagesize($_FILES['new_watermark']['tmp_name'])) {
        echo json_encode(['success' => false, 'message' => 'Файл не является изображением']);
        exit;
    }
    
    if (move_uploaded_file($_FILES['new_watermark']['tmp_name'], $targetPath)) {
        echo json_encode(['success' => true, 'message' => 'Водяной знак добавлен', 'filename' => $fileName]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Ошибка загрузки файла']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['watermark'])) {
    $settings = [
        'watermark'  => basename($_POST['watermark'] ?? ''),
        'size'       => max(5, min(90, intval($_POST['size'] ?? 30))),
        'opacity'    => max(0, min(100, intval($_POST['opacity'] ?? 80))),
        'position'   => $_POST['position'] ?? 'center'
    ];

    $settingsFile = __DIR__ . '/settings.json';
    if (file_put_contents($settingsFile, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))) {
        echo json_encode(['success' => true, 'message' => 'Настройки водяного знака сохранены']);
    } else {
        echo json_encode(['success' => false, 'message' => 'Ошибка сохранения файла']);
    }
    exit;
}

$settingsFile = __DIR__ . '/settings.json';
$defaultSettings = [
    'watermark' => '',
    'size'      => 30,
    'opacity'   => 80,
    'position'  => 'center'
];

$currentSettings = file_exists($settingsFile) 
    ? json_decode(file_get_contents($settingsFile), true) 
    : $defaultSettings;

$watermarks = glob(__DIR__ . '/watermarks/*.{png,jpg,jpeg,gif}', GLOB_BRACE);
?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Настройки водяного знака</title>
    <style>
    * {
        margin: 0;
        padding: 0;
        box-sizing: border-box;
    }
    body {
        font-family: 'Inter', system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
        background: #ffffff;
        padding: 32px 20px;
    }
    .container {
        max-width: 1280px;
        margin: 0 auto;
    }
    .page-header {
        margin-bottom: 32px;
    }
    .page-header h1 {
        font-size: 28px;
        font-weight: 600;
        color: #1a4d1a;
        letter-spacing: -0.3px;
        margin-bottom: 8px;
    }
    .page-header p {
        font-size: 16px;
        color: #4a4a4a;
        line-height: 1.4;
    }
    .card {
        background: #ffffff;
        border-radius: 20px;
        padding: 28px;
        margin-bottom: 24px;
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04), 0 1px 2px rgba(0, 0, 0, 0.03);
        transition: box-shadow 0.2s ease;
        border: 1px solid #e0e0e0;
    }
    .card:hover {
        box-shadow: 0 8px 24px rgba(0, 0, 0, 0.06);
    }
    .card-title {
        font-size: 20px;
        font-weight: 600;
        color: #1a3b1a;
        margin-bottom: 20px;
        padding-bottom: 12px;
        border-bottom: 2px solid #e8f0e6;
    }
    .form-group {
        margin-bottom: 24px;
    }
    .form-group label {
        display: block;
        font-weight: 500;
        font-size: 14px;
        color: #333333;
        margin-bottom: 8px;
    }
    select, input[type="range"], input[type="file"] {
        width: 100%;
        padding: 12px 14px;
        border: 1px solid #d0d0d0;
        border-radius: 14px;
        font-size: 15px;
        font-family: inherit;
        background: #ffffff;
        transition: all 0.2s;
        color: #1a1a1a;
    }
    select:focus, input:focus {
        outline: none;
        border-color: #3e9e3e;
        box-shadow: 0 0 0 3px rgba(62, 158, 62, 0.1);
    }
    .range-wrapper {
        display: flex;
        align-items: center;
        gap: 16px;
        flex-wrap: wrap;
    }
    .range-wrapper input {
        flex: 1;
        padding: 0;
    }
    .range-value {
        background: #eaf5e8;
        color: #236b23;
        padding: 6px 14px;
        border-radius: 40px;
        font-size: 14px;
        font-weight: 500;
        min-width: 65px;
        text-align: center;
    }
    .position-buttons {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(100px, 1fr));
        gap: 12px;
    }
    .pos-btn {
        padding: 12px 8px;
        background: #f7f7f7;
        border: 1px solid #d0d0d0;
        border-radius: 14px;
        cursor: pointer;
        text-align: center;
        font-size: 14px;
        font-weight: 500;
        color: #333333;
        transition: all 0.2s ease;
    }
    .pos-btn.active {
        background: #2c7a2c;
        border-color: #2c7a2c;
        color: white;
    }
    .pos-btn:hover:not(.active) {
        background: #e8f0e6;
        border-color: #b0c8ad;
    }
    .preview-area {
        margin-top: 24px;
        background: #fafafa;
        border-radius: 18px;
        padding: 20px;
        text-align: center;
        border: 1px solid #e0e0e0;
        display: flex;
        flex-direction: column;
        align-items: center;
    }
    .preview-label {
        font-size: 15px;
        font-weight: 600;
        color: #2c6e2c;
        margin-bottom: 16px;
        background: #eaf5e8;
        display: inline-block;
        padding: 6px 20px;
        border-radius: 40px;
        letter-spacing: 0.3px;
    }
    canvas {
        max-width: 100%;
        border-radius: 16px;
        box-shadow: 0 2px 12px rgba(0,0,0,0.08);
        background: #e0e0e0;
    }
    .submit-btn {
        background: #236b23;
        color: white;
        border: none;
        padding: 16px 28px;
        border-radius: 60px;
        font-size: 16px;
        font-weight: 600;
        cursor: pointer;
        width: 100%;
        transition: background 0.2s, transform 0.1s;
        box-shadow: 0 2px 6px rgba(0, 0, 0, 0.05);
    }
    .submit-btn:active {
        transform: scale(0.98);
        background: #1a551a;
    }
    .submit-btn:hover {
        background: #2a7a2a;
    }
    .upload-btn {
        background: #42a00c;
        margin-top: 15px;
    }
    .upload-btn:hover {
        background: #7c9912;
    }
    .upload-btn:active {
        background: #689c13;
        transform: scale(0.98);
    }
    .upload-area {
        margin-top: 20px;
        padding-top: 20px;
        border-top: 1px solid #e0e0e0;
    }
    .status-msg {
        margin-top: 10px;
        padding: 10px;
        border-radius: 10px;
        font-size: 14px;
        display: none;
    }
    .status-msg.success {
        background: #d4edda;
        color: #155724;
        display: block;
    }
    .status-msg.error {
        background: #f8d7da;
        color: #721c24;
        display: block;
    }
    @media (max-width: 768px) {
        body { padding: 20px 16px; }
        .card { padding: 20px; }
        .card-title { font-size: 18px; }
        .position-buttons { gap: 8px; }
        .pos-btn { padding: 10px 6px; font-size: 13px; }
        .page-header h1 { font-size: 24px; }
        .preview-label { font-size: 13px; padding: 4px 16px; }
    }
    </style>
</head>
<body>
<div class="container">
    <div class="page-header">
        <h1>Глобальные настройки водяного знака</h1>
        <p>Здесь вы настраиваете водяной знак, который будет автоматически накладываться на все фото в сделках.</p>
    </div>

    <div class="card">
        <div class="card-title">Водяной знак</div>
        <div class="form-group">
            <label>Выберите знак из библиотеки</label>
            <select id="watermarkSelect">
                <?php foreach ($watermarks as $wm): ?>
                    <?php $filename = basename($wm); ?>
                    <option value="<?= htmlspecialchars($filename) ?>" <?= ($filename === $currentSettings['watermark']) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($filename) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        
        <div class="upload-area">
            <label>Или загрузите новый водяной знак</label>
            <input type="file" id="newWatermarkInput" accept="image/png,image/jpeg,image/jpg,image/gif">
            <button class="submit-btn upload-btn" id="uploadWatermarkBtn">Загрузить новый водяной знак</button>
            <div id="uploadStatus" class="status-msg"></div>
        </div>
    </div>

    <div class="card">
        <div class="card-title">Параметры наложения</div>
        
        <div class="form-group">
            <label>Размер знака (% от ширины фото)</label>
            <div class="range-wrapper">
                <input type="range" id="size" min="5" max="90" value="<?= $currentSettings['size'] ?>" step="1">
                <span class="range-value" id="sizeVal"><?= $currentSettings['size'] ?>%</span>
            </div>
        </div>
        
        <div class="form-group">
            <label>Непрозрачность</label>
            <div class="range-wrapper">
                <input type="range" id="opacity" min="0" max="100" value="<?= $currentSettings['opacity'] ?>" step="1">
                <span class="range-value" id="opacityVal"><?= $currentSettings['opacity'] ?>%</span>
            </div>
        </div>
        
        <div class="form-group">
            <label>Положение на фото</label>
            <div class="position-buttons">
                <div class="pos-btn" data-pos="top-left">Верхний левый</div>
                <div class="pos-btn" data-pos="top-right">Верхний правый</div>
                <div class="pos-btn" data-pos="center">Центр</div>
                <div class="pos-btn" data-pos="bottom-left">Нижний левый</div>
                <div class="pos-btn" data-pos="bottom-right">Нижний правый</div>
            </div>
            <input type="hidden" id="position" value="<?= $currentSettings['position'] ?>">
        </div>

        <div class="preview-area">
            <div class="preview-label">Как будет выглядеть знак</div>
            <canvas id="previewCanvas" width="600" height="400"></canvas>
            <hr>
            <div style="font-size: 13px; color: #5a875a;">Настройки применяются ко всем фото автоматически</div>
        </div>
    </div>

    <div class="card">
        <button class="submit-btn" id="saveBtn">Сохранить глобальные настройки</button>
    </div>
</div>

<script>
const sizeSlider = document.getElementById('size');
const sizeVal = document.getElementById('sizeVal');
const opacitySlider = document.getElementById('opacity');
const opacityVal = document.getElementById('opacityVal');
const positionBtns = document.querySelectorAll('.pos-btn');
const positionInput = document.getElementById('position');
const watermarkSelect = document.getElementById('watermarkSelect');
const saveBtn = document.getElementById('saveBtn');
const uploadBtn = document.getElementById('uploadWatermarkBtn');
const newWatermarkInput = document.getElementById('newWatermarkInput');
const uploadStatus = document.getElementById('uploadStatus');
const canvas = document.getElementById('previewCanvas');
const ctx = canvas.getContext('2d');

let watermarkImg = null;
let demoImage = new Image();
demoImage.src = 'preview-demo.jpg';

demoImage.onload = () => updatePreview();

function loadWatermark() {
    const filename = watermarkSelect.value;
    if (!filename) return;
    
    watermarkImg = new Image();
    watermarkImg.crossOrigin = "Anonymous";
    watermarkImg.src = `watermarks/${filename}?t=${Date.now()}`;
    watermarkImg.onload = updatePreview;
}

function updatePreview() {
    if (!demoImage.complete) return;
    
    canvas.width = 600;
    canvas.height = 400;
    ctx.drawImage(demoImage, 0, 0, 600, 400);

    if (!watermarkImg) return;

    const sizePercent = parseInt(sizeSlider.value) / 100;
    const wmWidth = 600 * sizePercent;
    const wmHeight = watermarkImg.height * (wmWidth / watermarkImg.width);
    
    const opacity = parseInt(opacitySlider.value) / 100;
    const position = positionInput.value;

    let x = 0, y = 0;
    switch(position) {
        case 'top-left':    x = 20; y = 20; break;
        case 'top-right':   x = 600 - wmWidth - 20; y = 20; break;
        case 'bottom-left': x = 20; y = 400 - wmHeight - 20; break;
        case 'bottom-right':x = 600 - wmWidth - 20; y = 400 - wmHeight - 20; break;
        case 'center':      
        default:            x = (600 - wmWidth) / 2; y = (400 - wmHeight) / 2; break;
    }

    ctx.globalAlpha = opacity;
    ctx.drawImage(watermarkImg, x, y, wmWidth, wmHeight);
    ctx.globalAlpha = 1;
}

uploadBtn.addEventListener('click', async () => {
    const file = newWatermarkInput.files[0];
    if (!file) {
        uploadStatus.className = 'status-msg error';
        uploadStatus.textContent = 'Выберите файл для загрузки';
        setTimeout(() => uploadStatus.className = 'status-msg', 3000);
        return;
    }
    
    const formData = new FormData();
    formData.append('new_watermark', file);
    
    uploadStatus.className = 'status-msg';
    uploadStatus.textContent = 'Загрузка...';
    
    try {
        const res = await fetch(window.location.href, { method: 'POST', body: formData });
        const data = await res.json();
        
        if (data.success) {
            uploadStatus.className = 'status-msg success';
            uploadStatus.textContent = '.' + data.message;
            
            const option = document.createElement('option');
            option.value = data.filename;
            option.textContent = data.filename;
            watermarkSelect.appendChild(option);
            watermarkSelect.value = data.filename;
            loadWatermark();
            
            newWatermarkInput.value = '';
            setTimeout(() => uploadStatus.className = 'status-msg', 3000);
        } else {
            uploadStatus.className = 'status-msg error';
            uploadStatus.textContent = '.' + data.message;
            setTimeout(() => uploadStatus.className = 'status-msg', 3000);
        }
    } catch (e) {
        uploadStatus.className = 'status-msg error';
        uploadStatus.textContent = 'Ошибка соединения с сервером';
        setTimeout(() => uploadStatus.className = 'status-msg', 3000);
    }
});

saveBtn.addEventListener('click', async () => {
    const formData = new FormData();
    formData.append('watermark', watermarkSelect.value);
    formData.append('size', sizeSlider.value);
    formData.append('opacity', opacitySlider.value);
    formData.append('position', positionInput.value);

    try {
        const res = await fetch(window.location.href, { method: 'POST', body: formData });
        const data = await res.json();
        
        if (data.success) {
            alert('Настройки успешно сохранены!');
        } else {
            alert('Ошибка: ' + (data.message || 'Неизвестная ошибка'));
        }
    } catch (e) {
        alert('Ошибка соединения с сервером');
    }
});

sizeSlider.addEventListener('input', () => {
    sizeVal.textContent = sizeSlider.value + '%';
    updatePreview();
});

opacitySlider.addEventListener('input', () => {
    opacityVal.textContent = opacitySlider.value + '%';
    updatePreview();
});

positionBtns.forEach(btn => {
    btn.addEventListener('click', () => {
        positionBtns.forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
        positionInput.value = btn.dataset.pos;
        updatePreview();
    });
});

watermarkSelect.addEventListener('change', loadWatermark);

function setActivePosition(pos) {
    positionBtns.forEach(btn => {
        if (btn.dataset.pos === pos) {
            btn.classList.add('active');
        } else {
            btn.classList.remove('active');
        }
    });
}

loadWatermark();
setActivePosition('<?= $currentSettings['position'] ?>');
</script>
</body>
</html>