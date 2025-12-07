# GitHub 发布指南

## 步骤 1: 在 GitHub 上创建仓库

1. 登录 GitHub (https://github.com)
2. 点击右上角的 "+" 号，选择 "New repository"
3. 填写仓库信息：
   - Repository name: `rewrite-rules-manager`
   - Description: `WordPress 重定向规则管理插件 - 提供刷新重写规则、301重定向管理、404检测等功能`
   - 选择 Public（公开）或 Private（私有）
   - **不要**勾选 "Initialize this repository with a README"
   - 点击 "Create repository"

## 步骤 2: 连接本地仓库到 GitHub

在终端中执行以下命令（将 `YOUR_USERNAME` 替换为你的 GitHub 用户名）：

```bash
cd /Users/martin/Local\ Sites/qfacc/app/public/wp-content/plugins/rewrite-rules

# 添加远程仓库
git remote add origin https://github.com/etcis/rewrite-rules-manager.git

# 或者使用 SSH（如果你配置了 SSH key）
# git remote add origin git@github.com:etcis/rewrite-rules-manager.git

# 推送代码到 GitHub
git branch -M main
git push -u origin main
```

## 步骤 3: 创建 Release（可选）

1. 在 GitHub 仓库页面，点击 "Releases"
2. 点击 "Create a new release"
3. 填写信息：
   - Tag version: `v1.0.0`
   - Release title: `v1.0.0 - 初始版本`
   - Description: 复制 CHANGELOG.md 中的内容
   - 点击 "Publish release"

## 步骤 4: 更新插件信息（如果需要）

如果仓库地址不是 `etcis/rewrite-rules-manager`，请更新以下文件中的 URL：
- `rewrite-rules.php` (Plugin URI)
- `README.md` (技术支持部分)

## 后续更新

当需要发布新版本时：

```bash
# 1. 修改代码
# 2. 更新版本号（在 rewrite-rules.php 中）
# 3. 更新 CHANGELOG.md
# 4. 提交更改
git add .
git commit -m "版本更新: v1.0.1"
git tag v1.0.1
git push origin main
git push origin v1.0.1
```

## 注意事项

- 确保 `.gitignore` 文件已正确配置，避免提交敏感信息
- 发布前检查代码中是否有硬编码的路径或配置
- 确保所有功能都已测试
- 考虑添加截图到 README.md


