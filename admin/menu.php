<?php 
require_once __DIR__.'/_guard.php'; 
$pdo = db(); 

/* -------------------------------------------
   CONFIG
------------------------------------------- */
$uploadDir = __DIR__ . '/../public/uploads/';
$uploadUrl = '../public/uploads/'; // used in <img src="...">
$maxUploadBytes = 5 * 1024 * 1024; // 5MB
$allowedExt = ['jpg','jpeg','png','webp','gif'];
$message = $message ?? '';
$error   = $error   ?? '';

/* -------------------------------------------
   HELPERS
------------------------------------------- */
function safe_filename($name) {
    $name = preg_replace('/[^A-Za-z0-9_.-]/', '_', $name);
    // keep last 60 chars to avoid too-long filenames
    if (strlen($name) > 60) $name = substr($name, -60);
    return $name;
}

/** Save upload if present; returns [filename|null, errorMessage|null] */
function save_uploaded_image(string $field, string $uploadDir, array $allowedExt, int $maxBytes) {
    if (empty($_FILES[$field]['name'])) return [null, null];
    $f = $_FILES[$field];

    if (!isset($f['error']) || $f['error'] !== UPLOAD_ERR_OK) {
        $map = [
            UPLOAD_ERR_INI_SIZE=>'File too large (server limit).',
            UPLOAD_ERR_FORM_SIZE=>'File too large (form limit).',
            UPLOAD_ERR_PARTIAL=>'Upload incomplete.',
            UPLOAD_ERR_NO_FILE=>'No file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR=>'Missing temp folder.',
            UPLOAD_ERR_CANT_WRITE=>'Failed to write file.',
            UPLOAD_ERR_EXTENSION=>'Upload blocked by extension.',
        ];
        $err = $map[$f['error']] ?? 'Upload failed.';
        return [null, $err];
    }

    if ($f['size'] > $maxBytes) {
        return [null, 'Image exceeds maximum size (5MB).'];
    }

    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExt, true)) {
        return [null, 'Only JPG, PNG, WEBP, or GIF files are allowed.'];
    }

    if (!is_dir($uploadDir)) {
        if (!mkdir($uploadDir, 0755, true)) {
            return [null, 'Failed to create uploads directory.'];
        }
    }

    $base = time() . '_' . safe_filename(pathinfo($f['name'], PATHINFO_FILENAME)) . '.' . $ext;
    $dest = $uploadDir . $base;

    if (!is_uploaded_file($f['tmp_name'])) {
        return [null, 'Security check failed for uploaded file.'];
    }
    if (!move_uploaded_file($f['tmp_name'], $dest)) {
        return [null, 'Could not move uploaded file.'];
    }

    @chmod($dest, 0644);
    return [$base, null];
}

/** Delete an image file (ignore errors) */
function delete_image_if_exists(string $uploadDir, ?string $filename) {
    if (!$filename) return;
    $path = $uploadDir . $filename;
    if (is_file($path)) @unlink($path);
}

/* -------------------------------------------
   POST HANDLERS
------------------------------------------- */
if($_SERVER['REQUEST_METHOD'] === 'POST') { 
    $action = $_POST['action'] ?? '';

    // Add category
    if($action === 'add_category') {
        $name = trim($_POST['category_name'] ?? ''); 
        $sort_order = (int)($_POST['sort_order'] ?? 0);
        if($name !== '') {
            $pdo->prepare('INSERT INTO categories(name, sort_order) VALUES(?, ?)')->execute([$name, $sort_order]); 
            $message = 'Category added successfully!';
        } else {
            $error = 'Category name is required!';
        }
    }

    // Add item
    if($action === 'add') { 
        $name = trim($_POST['name'] ?? ''); 
        $price = (float)($_POST['price'] ?? 0); 
        $category = $_POST['category_id'] ?? '';

        // new category
        if($category === 'new' && !empty($_POST['new_category_name'])) {
            $newCategoryName = trim($_POST['new_category_name']);
            $maxOrder = $pdo->query('SELECT MAX(sort_order) as max_order FROM categories')->fetch()['max_order'] ?? 0;
            $stmt = $pdo->prepare('INSERT INTO categories(name, sort_order) VALUES(?, ?)');
            $stmt->execute([$newCategoryName, (int)$maxOrder + 1]);
            $category = (int)$pdo->lastInsertId();
        } else {
            $category = (int)$category;
        }

        // upload
        [$filename, $err] = save_uploaded_image('image', $uploadDir, $allowedExt, $maxUploadBytes);
        if ($err) { $error = $err; }
        $pdo->prepare('INSERT INTO items(category_id, name, price, image) VALUES(?, ?, ?, ?)')->execute([
            $category, $name, $price, $filename
        ]); 
        if (!$error) $message = 'Item added successfully!';
    }

    // Toggle active
    if($action === 'toggle') { 
        $id = (int)($_POST['id'] ?? 0); 
        $status = (int)($_POST['is_active'] ?? 0); 
        $pdo->prepare('UPDATE items SET is_active = ? WHERE id = ?')->execute([$status, $id]); 
        $message = 'Item status updated successfully!';
    }

    // Update item (from Edit modal)
    if ($action === 'update_item') {
        $id       = (int)($_POST['edit_id'] ?? 0);
        $name     = trim($_POST['edit_name'] ?? '');
        $price    = (float)($_POST['edit_price'] ?? 0);
        $category = $_POST['edit_category_id'] ?? '';

        // new category (within edit)
        if($category === 'new' && !empty($_POST['edit_new_category_name'])) {
            $newCat = trim($_POST['edit_new_category_name']);
            $maxOrder = $pdo->query('SELECT MAX(sort_order) as max_order FROM categories')->fetch()['max_order'] ?? 0;
            $pdo->prepare('INSERT INTO categories(name, sort_order) VALUES(?, ?)')->execute([$newCat, (int)$maxOrder + 1]);
            $category = (int)$pdo->lastInsertId();
        } else {
            $category = (int)$category;
        }

        // get current image
        $cur = $pdo->prepare('SELECT image FROM items WHERE id = ?');
        $cur->execute([$id]);
        $currentImage = $cur->fetchColumn();

        // new upload?
        [$newFile, $uErr] = save_uploaded_image('edit_image', $uploadDir, $allowedExt, $maxUploadBytes);
        if ($uErr) { $error = $uErr; }

        if ($newFile) {
            // replace image
            delete_image_if_exists($uploadDir, $currentImage);
            $pdo->prepare('UPDATE items SET category_id=?, name=?, price=?, image=? WHERE id=?')
                ->execute([$category, $name, $price, $newFile, $id]);
        } else {
            $pdo->prepare('UPDATE items SET category_id=?, name=?, price=? WHERE id=?')
                ->execute([$category, $name, $price, $id]);
        }
        if (!$error) $message = 'Item updated successfully!';
    }

    // Delete item
    if ($action === 'delete_item') {
        $id = (int)($_POST['delete_id'] ?? 0);
        // grab image to clean up
        $cur = $pdo->prepare('SELECT image FROM items WHERE id = ?');
        $cur->execute([$id]);
        $img = $cur->fetchColumn();
        // delete item
        $pdo->prepare('DELETE FROM items WHERE id = ?')->execute([$id]);
        // remove file
        delete_image_if_exists($uploadDir, $img);
        $message = 'Item deleted successfully!';
    }
}

/* -------------------------------------------
   FETCH FOR VIEW
------------------------------------------- */
$categories = $pdo->query('SELECT * FROM categories ORDER BY sort_order')->fetchAll(); 
$items = $pdo->query('SELECT i.*, c.name as category_name FROM items i JOIN categories c ON c.id = i.category_id ORDER BY c.sort_order, i.name')->fetchAll(); 
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Menu management and item administration">
    <title>Menu Management — Pradhan Cafe Admin</title>
    <link rel="stylesheet" href="../public/assets/css/style.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/gsap/3.12.2/gsap.min.js"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">

</head>
<body>
    <div class="container">
        <!-- Header -->
        <header class="menu-header">
            <div class="brand">
                <i class="fas fa-utensils"></i>
                Menu Management
            </div>
            <div class="header-actions">
                <a href="dashboard.php" class="btn secondary">
                    <i class="fas fa-arrow-left"></i>
                    Back to Dashboard
                </a>
            </div>
        </header>

        <!-- Success Message -->
        <?php if(!empty($message)): ?>
            <div class="success-message" id="success-message">
                <i class="fas fa-check-circle"></i>
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>
        
        <!-- Error Message -->
        <?php if(!empty($error)): ?>
            <div class="error-message" id="error-message">
                <i class="fas fa-exclamation-circle"></i>
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <!-- Add Item Form -->
        <div class="add-item-section">
            <div class="card" style="padding: 2rem;">
                <div class="section-header">
                    <h3>
                        <i class="fas fa-plus-circle"></i>
                        Add New Item
                    </h3>
                    <p class="section-subtitle">Create a new menu item for your cafe</p>
                </div>
                
                <form method="post" enctype="multipart/form-data" class="add-item-form" id="add-item-form">
                    <input type="hidden" name="action" value="add">
                    
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="category_id">
                                <i class="fas fa-folder"></i>
                                Category
                            </label>
                            <select name="category_id" id="category_id" required onchange="toggleNewCategory('new-category-group','new_category_name', this)">
                                <option value="">Select Category</option>
                                <?php foreach($categories as $category): ?>
                                    <option value="<?= (int)$category['id'] ?>"><?= htmlspecialchars($category['name']) ?></option>
                                <?php endforeach; ?>
                                <option value="new">+ Create New Category</option>
                            </select>
                        </div>
                        
                        <!-- New Category Form -->
                        <div class="form-group" id="new-category-group" style="display: none;">
                            <label for="new_category_name">
                                <i class="fas fa-plus-circle"></i>
                                New Category Name
                            </label>
                            <input type="text" id="new_category_name" name="new_category_name" placeholder="Enter new category name">
                        </div>
                        
                        <div class="form-group">
                            <label for="item_name">
                                <i class="fas fa-tag"></i>
                                Item Name
                            </label>
                            <input type="text" id="item_name" name="name" placeholder="Enter item name" required>
                        </div>
                        
                        <div class="form-group">
                            <label for="price">
                                <i class="fas fa-rupee-sign"></i>
                                Price
                            </label>
                            <input type="number" id="price" name="price" step="0.01" min="0" placeholder="0.00" required>
                        </div>
                        
                        <div class="form-group">
                            <label for="image">
                                <i class="fas fa-image"></i>
                                Image (Optional)
                            </label>
                            <div class="file-upload">
                                <input type="file" id="image" name="image" accept="image/*" onchange="previewImage(this,'image-preview','upload-placeholder')">
                                <div class="file-upload-display">
                                    <div class="upload-placeholder" id="upload-placeholder">
                                        <i class="fas fa-cloud-upload-alt"></i>
                                        <span>Click to upload image</span>
                                    </div>
                                    <img id="image-preview" class="image-preview" style="display: none;">
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="form-actions">
                        <button type="submit" class="btn add-btn">
                            <i class="fas fa-plus"></i>
                            Add Item to Menu
                        </button>
                        <button type="reset" class="btn secondary" onclick="resetForm('image-preview','upload-placeholder')">
                            <i class="fas fa-undo"></i>
                            Reset Form
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Items Grid -->
        <div class="items-section">
            <div class="card">
                <div class="section-header" style="padding: 2rem 2rem 1rem;">
                    <h3>
                        <i class="fas fa-list"></i>
                        Current Menu Items
                    </h3>
                    <div class="items-stats">
                        <span class="badge"><?= count($items) ?> total items</span>
                        <span class="badge success"><?= count(array_filter($items, fn($item) => $item['is_active'])) ?> active</span>
                    </div>
                </div>
                
                <?php if (empty($items)): ?>
                    <div class="empty-state">
                        <i class="fas fa-utensils"></i>
                        <h4>No Menu Items</h4>
                        <p>Add your first menu item using the form above.</p>
                    </div>
                <?php else: ?>
                    <div class="items-grid" id="items-grid">
                        <?php foreach($items as $index => $item): ?>
                            <div class="menu-item-card <?= $item['is_active'] ? 'active' : 'inactive' ?>"
                                 data-item-id="<?= (int)$item['id'] ?>"
                                 data-name="<?= htmlspecialchars($item['name']) ?>"
                                 data-price="<?= htmlspecialchars($item['price']) ?>"
                                 data-category-id="<?= (int)$item['category_id'] ?>"
                                 data-image="<?= htmlspecialchars($item['image'] ?? '') ?>"
                                 data-image-url="<?= $item['image'] ? ($uploadUrl . htmlspecialchars($item['image'])) : 'https://images.unsplash.com/photo-1495474472287-4d71bcdd2085?w=600&h=400&fit=crop' ?>"
                                 data-active="<?= (int)$item['is_active'] ?>"
                            >
                                <div class="item-image-container">
                                    <img src="<?= $item['image'] ? $uploadUrl . htmlspecialchars($item['image']) : 'https://images.unsplash.com/photo-1495474472287-4d71bcdd2085?w=300&h=200&fit=crop' ?>" 
                                         alt="<?= htmlspecialchars($item['name']) ?>"
                                         class="item-image">
                                    
                                    <div class="item-status">
                                        <span class="status-indicator <?= $item['is_active'] ? 'active' : 'inactive' ?>">
                                            <i class="fas fa-circle"></i>
                                            <?= $item['is_active'] ? 'Active' : 'Hidden' ?>
                                        </span>
                                    </div>
                                </div>
                                
                                <div class="item-content">
                                    <div class="item-header">
                                        <h4 class="item-name"><?= htmlspecialchars($item['name']) ?></h4>
                                        <span class="item-price"><?= currency($item['price']) ?></span>
                                    </div>
                                    
                                    <div class="item-category">
                                        <i class="fas fa-folder"></i>
                                        <?= htmlspecialchars($item['category_name']) ?>
                                    </div>
                                    
                                    <div class="item-actions">
                                        <form method="post" style="display: inline;" onsubmit="return confirmToggle(this)">
                                            <input type="hidden" name="action" value="toggle">
                                            <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                                            <input type="hidden" name="is_active" value="<?= $item['is_active'] ? 0 : 1 ?>">
                                            
                                            <button type="submit" class="action-btn toggle-btn <?= $item['is_active'] ? 'hide' : 'show' ?>">
                                                <i class="fas <?= $item['is_active'] ? 'fa-eye-slash' : 'fa-eye' ?>"></i>
                                                <?= $item['is_active'] ? 'Hide' : 'Show' ?>
                                            </button>
                                        </form>
                                        
                                        <button class="action-btn edit-btn" onclick="editItem(<?= (int)$item['id'] ?>)">
                                            <i class="fas fa-edit"></i>
                                            Edit
                                        </button>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- EDIT MODAL -->
    <div id="editModal" class="fixed inset-0 hidden items-center justify-center p-6" style="background:rgba(0,0,0,0.6); z-index: 9999;">
      <div class="relative w-full max-w-3xl bg-[#0f1630] rounded-2xl p-4 border border-white/10">
        <button type="button" id="closeEditModal" class="absolute -top-3 -right-3 bg-white text-black rounded-full w-8 h-8">✕</button>
        <h3 class="text-lg text-white mb-4 flex items-center gap-2"><i class="fas fa-pen-to-square"></i> Edit Menu Item</h3>

        <form id="editForm" method="post" enctype="multipart/form-data">
          <input type="hidden" name="action" value="update_item">
          <input type="hidden" name="edit_id" id="edit_id">

          <div class="form-grid">
              <div class="form-group">
                  <label for="edit_category_id"><i class="fas fa-folder"></i> Category</label>
                  <select name="edit_category_id" id="edit_category_id" required onchange="toggleNewCategory('edit-new-category-group','edit_new_category_name', this)">
                      <option value="">Select Category</option>
                      <?php foreach($categories as $category): ?>
                        <option value="<?= (int)$category['id'] ?>"><?= htmlspecialchars($category['name']) ?></option>
                      <?php endforeach; ?>
                      <option value="new">+ Create New Category</option>
                  </select>
              </div>

              <div class="form-group" id="edit-new-category-group" style="display:none;">
                  <label for="edit_new_category_name"><i class="fas fa-plus-circle"></i> New Category Name</label>
                  <input type="text" id="edit_new_category_name" name="edit_new_category_name" placeholder="Enter new category name">
              </div>

              <div class="form-group">
                  <label for="edit_name"><i class="fas fa-tag"></i> Item Name</label>
                  <input type="text" id="edit_name" name="edit_name" required>
              </div>

              <div class="form-group">
                  <label for="edit_price"><i class="fas fa-rupee-sign"></i> Price</label>
                  <input type="number" id="edit_price" name="edit_price" step="0.01" min="0" required>
              </div>

              <div class="form-group">
                  <label><i class="fas fa-image"></i> Current Image</label>
                  <div class="file-upload-display" style="height:120px;">
                      <img id="edit_current_preview" class="image-preview" style="display:block; object-fit:cover;">
                  </div>
              </div>

              <div class="form-group">
                  <label for="edit_image"><i class="fas fa-image"></i> Replace Image (Optional)</label>
                  <div class="file-upload">
                      <input type="file" id="edit_image" name="edit_image" accept="image/*" onchange="previewImage(this,'edit_new_preview','edit_new_placeholder')">
                      <div class="file-upload-display">
                          <div class="upload-placeholder" id="edit_new_placeholder">
                              <i class="fas fa-cloud-upload-alt"></i>
                              <span>Click to upload new image</span>
                          </div>
                          <img id="edit_new_preview" class="image-preview" style="display:none;">
                      </div>
                  </div>
              </div>
          </div>

          <div class="form-actions" style="margin-top: 1rem;">
              <button type="submit" class="btn add-btn"><i class="fas fa-save"></i> Save Changes</button>

              <!-- Delete -->
              <form id="deleteForm" method="post" style="display:inline;">
                  <input type="hidden" name="action" value="delete_item">
                  <input type="hidden" name="delete_id" id="delete_id">
                  <button type="button" class="btn" style="background:rgba(239,68,68,0.1); border:1px solid #ef4444; color:#ef4444;"
                          onclick="confirmDelete()">
                      <i class="fas fa-trash"></i> Delete Item
                  </button>
              </form>
          </div>
        </form>
      </div>
    </div>

    <script>
        // GSAP page entrance
        gsap.timeline()
            .from(".menu-header", {duration: 0.8, y: -30, ease: "power2.out"})
            .from(".add-item-section", {duration: 0.8, y: 30, ease: "power2.out"}, "-=0.4")
            .from(".items-section", {duration: 0.8, y: 30, ease: "power2.out"}, "-=0.6")
            .from(".menu-item-card", {duration: 0.5, y: 20, stagger: 0.05, ease: "power2.out"}, "-=0.4");

        <?php if(!empty($message)): ?>
        gsap.from("#success-message", {duration: 0.5, x: 50, opacity: 0, ease: "power2.out", delay: 0.5});
        setTimeout(() => { gsap.to("#success-message", {duration: 0.5, x: 50, opacity: 0, ease: "power2.in"}); }, 5000);
        <?php endif; ?>
        <?php if(!empty($error)): ?>
        gsap.from("#error-message", {duration: 0.5, x: 50, opacity: 0, ease: "power2.out", delay: 0.5});
        setTimeout(() => { gsap.to("#error-message", {duration: 0.5, x: 50, opacity: 0, ease: "power2.in"}); }, 7000);
        <?php endif; ?>

        // Show/hide "new category" rows (add & edit)
        function toggleNewCategory(groupId, inputId, selectEl){
            const group = document.getElementById(groupId);
            const input = document.getElementById(inputId);
            if ((selectEl?.value || '') === 'new') {
                group.style.display = 'block';
                if (input) input.required = true;
                gsap.from(group, {duration: 0.25, y:-10, opacity:0, ease:"power2.out"});
            } else {
                group.style.display = 'none';
                if (input) { input.required = false; input.value = ''; }
            }
        }

        // Image preview (reusable)
        function previewImage(input, previewId, placeholderId) {
            const file = input.files?.[0];
            const preview = document.getElementById(previewId);
            const placeholder = document.getElementById(placeholderId);
            if (file) {
                const reader = new FileReader();
                reader.onload = (e) => {
                    preview.src = e.target.result;
                    preview.style.display = 'block';
                    if (placeholder) placeholder.style.display = 'none';
                };
                reader.readAsDataURL(file);
            } else {
                if (preview) preview.style.display = 'none';
                if (placeholder) placeholder.style.display = 'flex';
            }
        }

        function resetForm(previewId, placeholderId) {
            const p = document.getElementById(previewId);
            const ph = document.getElementById(placeholderId);
            if (p) p.style.display = 'none';
            if (ph) ph.style.display = 'flex';
        }

        function confirmToggle(form) {
            const action = form.querySelector('button').textContent.trim();
            return confirm(`Are you sure you want to ${action.toLowerCase()} this item?`);
        }

        // ===== EDIT LOGIC =====
        const editModal = document.getElementById('editModal');
        const closeEditModal = document.getElementById('closeEditModal');
        const editForm = document.getElementById('editForm');
        const deleteForm = document.getElementById('deleteForm');

        function openEditModal(){ 
            editModal.classList.remove('hidden');
            editModal.classList.add('flex');
            gsap.fromTo(editModal, {opacity:0}, {opacity:1, duration:0.2});
        }
        function closeModal(){
            gsap.to(editModal, {opacity:0, duration:0.2, onComplete: () => {
                editModal.classList.add('hidden');
                editModal.classList.remove('flex');
            }});
        }
        closeEditModal.addEventListener('click', closeModal);
        editModal.addEventListener('click', (e)=>{ if(e.target === editModal) closeModal(); });

        function editItem(id){
    const card = document.querySelector(`.menu-item-card[data-item-id="${id}"]`);
    if(!card) return;

    // fill fields
    document.getElementById('edit_id').value = id;
    document.getElementById('delete_id').value = id;

    document.getElementById('edit_name').value = card.dataset.name || '';
    document.getElementById('edit_price').value = card.dataset.price || '';

    // FIXED: cast and toggle
    document.getElementById('edit_category_id').value = String(card.dataset.categoryId || '');
    toggleNewCategory('edit-new-category-group','edit_new_category_name',
                      document.getElementById('edit_category_id'));

    // image preview
    const curImg = card.dataset.imageUrl || '';
    document.getElementById('edit_current_preview').src = curImg;

    // reset replace image area
    resetForm('edit_new_preview','edit_new_placeholder');

    openEditModal();
}


        function confirmDelete(){
            if(confirm('Delete this item permanently? This cannot be undone.')) {
                deleteForm.submit();
            }
        }

        // Form submission animation (add form)
        document.getElementById('add-item-form').addEventListener('submit', function(){
            const btn = this.querySelector('.add-btn');
            gsap.to(btn, {duration: 0.1, scale: 0.95, ease: "power2.out"})
                .then(() => gsap.to(btn, {duration: 0.2, scale: 1, ease: "bounce.out"}));
        });

        // Hover effects
        document.querySelectorAll('.menu-item-card').forEach(card => {
            card.addEventListener('mouseenter', function() {
                gsap.to(this, {duration: 0.3, y: -8, scale: 1.02, ease: "power2.out"});
            });
            card.addEventListener('mouseleave', function() {
                gsap.to(this, {duration: 0.3, y: 0, scale: 1, ease: "power2.out"});
            });
        });

        // Click feedback
        document.querySelectorAll('.action-btn').forEach(btn => {
            btn.addEventListener('click', function() {
                gsap.to(this, {duration: 0.1, scale: 0.9, ease: "power2.out"})
                    .then(() => gsap.to(this, {duration: 0.2, scale: 1, ease: "bounce.out"}));
            });
        });
    </script>

    <style>
        .menu-header { display:flex; justify-content:space-between; align-items:center; padding:2rem 0; border-bottom:1px solid var(--glass-border); margin-bottom:2rem; }
        .success-message { background:rgba(62,207,142,0.1); border:1px solid var(--success); color:var(--success); padding:1rem 1.5rem; border-radius:12px; margin-bottom:2rem; display:flex; align-items:center; gap:.75rem; font-weight:500; }
        .error-message { background:rgba(239,68,68,0.1); border:1px solid var(--error); color:var(--error); padding:1rem 1.5rem; border-radius:12px; margin-bottom:2rem; display:flex; align-items:center; gap:.75rem; font-weight:500; }
        .add-item-section { margin-bottom:3rem; }
        .section-header { margin-bottom:2rem; }
        .section-header h3 { display:flex; align-items:center; gap:.75rem; margin-bottom:.5rem; color:var(--gold-primary); }
        .section-subtitle { color:var(--text-secondary); margin:0; }
        .form-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(250px,1fr)); gap:2rem; margin-bottom:2rem; }
        .form-group label { display:flex; align-items:center; gap:.5rem; margin-bottom:.75rem; color:var(--text-primary); font-weight:500; }
        .form-group input, .form-group select { width:100%; padding:1rem; background:var(--bg-secondary); border:1px solid var(--glass-border); border-radius:12px; color:var(--text-primary); font-size:1rem; transition:all .3s ease; }
        .form-group input:focus, .form-group select:focus { border-color:var(--gold-primary); box-shadow:0 0 0 3px var(--gold-soft); }
        .file-upload { position:relative; }
        .file-upload input[type="file"] { position:absolute; opacity:0; width:100%; height:100%; cursor:pointer;z-index:999; }
        .file-upload-display { width:100%; height:120px; border:2px dashed var(--glass-border); border-radius:12px; position:relative; overflow:hidden; transition:all .3s ease; }
        .file-upload:hover .file-upload-display { border-color:var(--gold-primary); background:var(--gold-soft); }
        .upload-placeholder { display:flex; flex-direction:column; align-items:center; justify-content:center; height:100%; color:var(--text-secondary); gap:.5rem; }
        .upload-placeholder i { font-size:2rem; }
        .image-preview { width:100%; height:100%; object-fit:cover; }
        .form-actions { display:flex; gap:1rem; justify-content:flex-start; flex-wrap:wrap; }
        .items-stats { display:flex; gap:.75rem; }
        .badge { background:var(--gold-primary); color:var(--text-inverse); padding:.25rem .75rem; border-radius:50px; font-size:.8rem; font-weight:600; }
        .badge.success { background:var(--success); }
        .items-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(320px,1fr)); gap:2rem; padding:2rem; }
        .menu-item-card { background:var(--glass-bg); backdrop-filter:blur(20px); border:1px solid var(--glass-border); border-radius:20px; overflow:hidden; transition:all .3s ease; position:relative; }
        .menu-item-card.inactive { opacity:.5; filter:grayscale(.5); }
        .menu-item-card:hover { box-shadow:var(--shadow-glow); }
        .item-image-container { position:relative; height:200px; overflow:hidden; }
        .item-image { width:100%; height:100%; object-fit:cover; transition:transform .3s ease; }
        .menu-item-card:hover .item-image { transform:scale(1.05); }
        .item-status { position:absolute; top:1rem; right:1rem; }
        .status-indicator { background:var(--glass-bg); backdrop-filter:blur(20px); padding:.5rem 1rem; border-radius:50px; font-size:.8rem; font-weight:600; display:flex; align-items:center; gap:.5rem; border:1px solid var(--glass-border); }
        .status-indicator.active { color:var(--success); border-color:var(--success); }
        .status-indicator.inactive { color:var(--text-muted); border-color:var(--text-muted); }
        .item-content { padding:1.5rem; }
        .item-header { display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:1rem; }
        .item-name { margin:0; color:var(--text-primary); font-size:1.1rem; }
        .item-price { color:var(--gold-primary); font-weight:700; font-size:1.2rem; }
        .item-category { display:flex; align-items:center; gap:.5rem; color:var(--text-secondary); font-size:.9rem; margin-bottom:1.5rem; }
        .item-actions { display:flex; gap:.75rem; }
        .action-btn { display:flex; align-items:center; gap:.5rem; padding:.5rem 1rem; border:none; border-radius:8px; font-size:.9rem; font-weight:500; cursor:pointer; transition:all .3s ease; text-decoration:none; }
        .toggle-btn.hide { background:rgba(239,68,68,0.1); color:var(--error); border:1px solid var(--error); }
        .toggle-btn.show { background:rgba(62,207,142,0.1); color:var(--success); border:1px solid var(--success); }
        .edit-btn { background:rgba(59,130,246,0.1); color:var(--info); border:1px solid var(--info); }
        .action-btn:hover { transform:translateY(-2px); }
        .empty-state { text-align:center; padding:4rem 2rem; color:var(--text-secondary); }
        .empty-state i { font-size:4rem; margin-bottom:1rem; color:var(--text-muted); }
        .empty-state h4 { margin-bottom:.5rem; color:var(--text-primary); }
        @media (max-width:768px){
            .menu-header { flex-direction:column; gap:1rem; align-items:stretch; }
            .form-grid { grid-template-columns:1fr; }
            .form-actions { justify-content:stretch; }
            .form-actions .btn { flex:1; }
            .items-grid { grid-template-columns:1fr; padding:1rem; }
            .item-header { flex-direction:column; gap:.5rem; }
        }
    </style>
</body>
</html>
