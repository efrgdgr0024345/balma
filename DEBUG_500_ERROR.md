# 🔧 DEBUGGING HTTP 500 ERROR

## What We Fixed

### **1. load_project.php - Simplified & Robust**
- Removed complex try-catch
- Better error messages
- Clearer error codes

### **2. app-api.js - Better Error Logging**
- Shows actual server error
- Logs response details
- Helps diagnose issues

### **3. debug_projects.php - NEW DEBUG ENDPOINT**
- Shows what projects exist
- Shows file details
- Helps troubleshoot

---

## 🔍 Step 1: Clear Browser Cache

**IMPORTANT: Do this first!**

```
Ctrl + Shift + R (Windows/Linux)
Cmd + Shift + R (Mac)
```

Or use Incognito/Private browsing window.

---

## 🧪 Step 2: Test Save

1. Open GIS Pro
2. Enter coordinates (or right-click map)
3. Click "BAL AUDIT"
4. Wait for it to complete
5. Click "💾 SAVE"

### **What to look for:**

**Console should show:**
```
> ✅ Project saved: [8-digit number] (v1 - New)
```

**Alert should say:**
```
Project saved!

ID: [8-digit number]
Version: v1
Location: [address or coordinates]

You can now load this project anytime.
```

If save fails, check:
- Browser console for errors (F12)
- Network tab to see save_project.php response

---

## 🔍 Step 3: Check What Was Saved

### **Option A: Use Debug Endpoint**

Open in browser:
```
https://easyai.com.au/natasha/liveapi/debug_projects.php
```

Should show JSON like:
```json
{
  "projectsDir": "/path/to/projects",
  "exists": true,
  "projects": [
    {
      "name": "12345678_v1",
      "files": [
        {
          "name": "project_manifest.json",
          "size": 45678,
          "readable": true
        },
        {
          "name": "project_info.json",
          "size": 234,
          "readable": true
        }
      ]
    }
  ]
}
```

**Check:**
- ✅ `exists` should be `true`
- ✅ Project folder should be listed
- ✅ Both JSON files should exist
- ✅ Files should be readable

### **Option B: Check Server Directly**

If you have server access:
```bash
cd /path/to/gis-pro/projects
ls -la
```

Should see folders like:
```
12345678_v1/
12345678_v2/
98765432_v1/
```

Check inside one:
```bash
cd 12345678_v1
ls -la
cat project_info.json
```

Should see:
```json
{
  "id": "12345678",
  "name": "12345678_v1",
  "displayName": "...",
  "version": 1,
  ...
}
```

---

## 🧪 Step 4: Test Load

1. Click "📂 LOAD"
2. Modal should open

### **What to look for:**

**If projects list shows:**
```
✅ Load worked!
```

**If modal shows error:**
```
Check browser console (F12)
```

**Console errors to check:**

**Error: "HTTP 500"**
→ Server error in load_project.php
→ Check debug endpoint to see if files exist

**Error: "Project not found"**
→ Project folder doesn't exist
→ Check projects directory

**Error: "Manifest not found"**
→ project_manifest.json missing
→ Save didn't complete properly

**Error: "Invalid JSON"**
→ Manifest file is corrupted
→ Check file contents

---

## 📋 Common Issues & Fixes

### **Issue 1: "HTTP 500" on load**

**Cause:** Server can't read the file

**Check:**
1. Does project folder exist?
2. Does project_manifest.json exist?
3. Is file readable?

**Fix:**
```bash
# Check permissions
chmod 755 projects/
chmod 644 projects/*/project_manifest.json
chmod 644 projects/*/project_info.json
```

---

### **Issue 2: "Project not found"**

**Cause:** Folder name mismatch

**Check:**
1. What's the folder name?
2. What name is being requested?

**Debug:**
- Check debug_projects.php
- Compare folder name to what's in modal

**Common cause:**
- Browser cache showing old project names
- Clear cache and retry

---

### **Issue 3: "Invalid JSON"**

**Cause:** Manifest file is corrupted

**Check:**
```bash
cat projects/12345678_v1/project_manifest.json | head -50
```

**Look for:**
- Missing closing braces `}`
- Syntax errors
- Incomplete file

**Fix:**
- Delete corrupted project
- Re-save from GIS Pro

---

### **Issue 4: Load modal shows "Loading..." forever**

**Cause:** list_projects.php not responding

**Check:**
1. Open browser console (F12)
2. Check Network tab
3. Look for list_projects.php request

**Possible errors:**
- 404: File not found
- 500: Server error
- CORS error: Check headers

---

## 🔧 Advanced Debugging

### **Enable Detailed Logging:**

1. Open browser console (F12)
2. Try to load project
3. Watch console output

**You should see:**
```
> 📂 Loading project: 12345678_v1
> Response status: 200 OK
> ✅ Project loaded
```

**If error:**
```
> 📂 Loading project: 12345678_v1
> Response status: 500 Internal Server Error
> Error details: {...}
> Error response: [actual error]
```

### **Check Network Tab:**

1. F12 → Network tab
2. Try to load project
3. Find load_project.php request
4. Click on it
5. Check "Response" tab

**Should see:**
```json
{
  "ok": true,
  "manifest": {...},
  "projectName": "12345678_v1"
}
```

**If error:**
```json
{
  "ok": false,
  "error": "Actual error message"
}
```

---

## ✅ Verification Checklist

After fixing, verify:

- [ ] Can save project (see success message)
- [ ] Can see project in debug endpoint
- [ ] Can open load modal
- [ ] Can see project in list
- [ ] Can click project to load
- [ ] Map restores correctly
- [ ] All layers visible
- [ ] No console errors

---

## 📞 If Still Not Working

**Gather this info:**

1. **Browser console output** (full error)
2. **Network tab** (load_project.php response)
3. **Debug endpoint output** (debug_projects.php)
4. **Server error logs** (if accessible)

**Check:**
```bash
# On server
tail -f /var/log/apache2/error.log
# or
tail -f /var/log/nginx/error.log
```

Look for PHP errors when you try to load.

---

## 🎯 Quick Test Script

Save this to test manually:

```bash
# On server
cd /path/to/gis-pro

# Check projects exist
ls -la projects/

# Test a specific project
PROJECT="12345678_v1"

# Check folder
ls -la projects/$PROJECT/

# Check manifest
cat projects/$PROJECT/project_manifest.json | head -20

# Test JSON is valid
cat projects/$PROJECT/project_manifest.json | python -m json.tool > /dev/null && echo "✓ Valid JSON" || echo "✗ Invalid JSON"

# Check file permissions
stat projects/$PROJECT/project_manifest.json
```

---

## 🔄 Clean Slate Test

If nothing works, try a clean test:

```bash
# On server - backup and clear
mv projects projects_backup
mkdir projects
chmod 755 projects
```

Then in browser:
1. Clear cache (Ctrl+Shift+R)
2. Do fresh BAL AUDIT
3. Save project
4. Try to load

If this works → problem was old data
If this fails → problem is in code

---

## 📊 Summary

**The error happens because:**
- load_project.php returns HTTP 500
- This means PHP crashed/errored
- Could be file not found, permissions, or corrupt data

**How to fix:**
1. Clear browser cache
2. Check debug endpoint
3. Verify files exist
4. Check file permissions
5. Look at actual error in console

**Most likely cause:**
- Browser cache (old code running)
- File permissions
- Missing files

**Quick fix:**
```
Ctrl+Shift+R → Save → Load
```

Should work!
