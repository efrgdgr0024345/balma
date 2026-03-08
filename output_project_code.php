<?php
// Define the absolute base directory of the project.
$projectBaseDir = __DIR__;

/**
 * MODE 1: OUTPUT GENERATION
 * If the form was submitted, we switch to text/plain and output the data.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Set headers for raw text output
    header('Content-Type: text/plain; charset=utf-8');
    // Optional: Force download
    // header('Content-Disposition: attachment; filename="project_dump.txt"');

    $selectedFiles = $_POST['files'] ?? [];

    if (empty($selectedFiles)) {
        echo "No files were selected.";
        exit;
    }

    // --- The Original Output Function ---
    function output_file_content($filePath, $baseDir) {
        $displayPath = str_replace($baseDir, '', $filePath);
        $displayPath = str_replace('\\', '/', $displayPath); 

        echo "======================================================================\n";
        echo "File Path: " . $displayPath . "\n";
        echo "======================================================================\n\n";

        if (file_exists($filePath)) {
            echo file_get_contents($filePath);
        } else {
            echo "!!! ERROR: File not found at this location. !!!";
        }

        echo "\n\n--- END OF FILE ---\n\n\n\n";
    }

    // Loop through selected files
    foreach ($selectedFiles as $relativePath) {
        // SECURITY: Prevent Directory Traversal Attacks
        // We reconstruct the path and ensure it is truly inside the project directory.
        $realBase = realpath($projectBaseDir);
        $targetPath = realpath($projectBaseDir . '/' . $relativePath);

        if ($targetPath && strpos($targetPath, $realBase) === 0 && is_file($targetPath)) {
            output_file_content($targetPath, $projectBaseDir);
        } else {
            // If someone tries to hack the input to access ../../etc/passwd, ignore it or warn.
            echo "!!! SECURITY WARNING: Skipped invalid or unsafe path: $relativePath !!!\n\n";
        }
    }

    // Stop execution so HTML doesn't render at the bottom
    exit; 
}

/**
 * MODE 2: USER INTERFACE
 * If the page is loaded normally, we render the HTML form.
 */

// Function to recursively build the HTML tree
function buildFileTree($dir, $baseDir) {
    $items = scandir($dir);
    $listItems = [];

    foreach ($items as $item) {
        // Skip current/parent folders and hidden files (starting with .)
        if ($item === '.' || $item === '..' || strpos($item, '.') === 0) {
            continue;
        }

        $path = $dir . DIRECTORY_SEPARATOR . $item;
        $relativePath = str_replace($baseDir . DIRECTORY_SEPARATOR, '', $path);
        
        // Skip this script itself to prevent confusion
        if ($path === __FILE__) {
            continue;
        }

        if (is_dir($path)) {
            // Recursive call for directories
            $html = '<li class="folder">';
            $html .= '<label><input type="checkbox" class="folder-check"> <strong>📁 ' . htmlspecialchars($item) . '</strong></label>';
            $html .= '<ul>' . buildFileTree($path, $baseDir) . '</ul>';
            $html .= '</li>';
            $listItems[] = $html;
        } else {
            // File item
            $listItems[] = '<li class="file"><label><input type="checkbox" name="files[]" value="' . htmlspecialchars($relativePath) . '"> 📄 ' . htmlspecialchars($item) . '</label></li>';
        }
    }
    return implode('', $listItems);
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Project File Exporter</title>
    <style>
        body { font-family: sans-serif; padding: 20px; background: #f4f4f4; }
        .container { max-width: 800px; margin: 0 auto; background: white; padding: 20px; border-radius: 8px; box-shadow: 0 2px 5px rgba(0,0,0,0.1); }
        h1 { margin-top: 0; }
        ul { list-style-type: none; padding-left: 20px; }
        li { margin: 5px 0; }
        .folder > ul { display: none; border-left: 1px solid #ccc; margin-left: 5px; }
        .folder.open > ul { display: block; }
        .folder > label { cursor: pointer; user-select: none; }
        button.submit-btn {
            position: sticky; bottom: 20px; float: right;
            background: #28a745; color: white; border: none; 
            padding: 15px 30px; font-size: 16px; border-radius: 5px; 
            cursor: pointer; box-shadow: 0 4px 6px rgba(0,0,0,0.2);
        }
        button.submit-btn:hover { background: #218838; }
        .controls { margin-bottom: 15px; padding-bottom: 10px; border-bottom: 1px solid #eee; }
    </style>
</head>
<body>

<div class="container">
    <h1>Select Files to Output</h1>
    
    <form method="post" target="_blank">
        <div class="controls">
            <button type="button" id="expandAll">Expand All</button>
            <button type="button" id="collapseAll">Collapse All</button>
            <button type="button" id="selectAll">Select All Files</button>
            <button type="button" id="deselectAll">Deselect All</button>
        </div>

        <ul id="fileTree">
            <?php echo buildFileTree($projectBaseDir, $projectBaseDir); ?>
        </ul>

        <button type="submit" class="submit-btn">Generate Output</button>
    </form>
</div>

<script>
    // Toggle folder visibility
    document.querySelectorAll('.folder > label').forEach(label => {
        label.addEventListener('click', function(e) {
            // If clicking the checkbox specifically, don't toggle the folder unless desired.
            // Logic: Clicking text opens folder, clicking checkbox selects files.
            if (e.target.type !== 'checkbox') {
                e.preventDefault();
                this.parentElement.classList.toggle('open');
            }
        });
    });

    // Logic: If folder checkbox is clicked, select/deselect all children
    document.querySelectorAll('.folder-check').forEach(check => {
        check.addEventListener('change', function() {
            const parentLi = this.closest('li');
            const childrenChecks = parentLi.querySelectorAll('input[type="checkbox"]');
            childrenChecks.forEach(child => child.checked = this.checked);
        });
    });

    // Control buttons
    document.getElementById('expandAll').onclick = () => document.querySelectorAll('.folder').forEach(el => el.classList.add('open'));
    document.getElementById('collapseAll').onclick = () => document.querySelectorAll('.folder').forEach(el => el.classList.remove('open'));
    
    document.getElementById('selectAll').onclick = () => {
        document.querySelectorAll('input[type="checkbox"]').forEach(el => el.checked = true);
    };
    document.getElementById('deselectAll').onclick = () => {
        document.querySelectorAll('input[type="checkbox"]').forEach(el => el.checked = false);
    };
</script>

</body>
</html>