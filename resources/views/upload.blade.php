<!DOCTYPE html>
<html>
<head>
    <title>Image Upload Test</title>
</head>
<body>

    <h2>Upload Image for Persistent Storage</h2>

    <form action="/upload-image" method="POST" enctype="multipart/form-data">
        @csrf

        <input type="file" name="image" required>
        <br><br>
        <button type="submit">Upload Image</button>
    </form>

</body>
</html>
