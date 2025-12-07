#!/bin/bash

# GitHub 推送脚本
# 使用方法：在终端执行 ./push-to-github.sh

cd "$(dirname "$0")"

echo "=========================================="
echo "准备推送代码到 GitHub"
echo "=========================================="
echo ""
echo "仓库地址: https://github.com/mopalie/rewrite-rules-manager.git"
echo ""

# 检查是否已配置远程仓库
if ! git remote get-url origin &>/dev/null; then
    echo "配置远程仓库..."
    git remote add origin https://github.com/mopalie/rewrite-rules-manager.git
fi

# 确保分支名称是 main
git branch -M main

echo "开始推送..."
echo ""
echo "提示：如果提示输入用户名，请输入: mopalie"
echo "提示：如果提示输入密码，请输入你的 GitHub Personal Access Token"
echo "      (不是你的 GitHub 密码)"
echo ""
echo "如果没有 Token，请访问: https://github.com/settings/tokens"
echo "创建新 token，勾选 'repo' 权限"
echo ""

# 执行推送
git push -u origin main

if [ $? -eq 0 ]; then
    echo ""
    echo "=========================================="
    echo "✅ 推送成功！"
    echo "=========================================="
    echo ""
    echo "你的代码已发布到："
    echo "https://github.com/mopalie/rewrite-rules-manager"
    echo ""
else
    echo ""
    echo "=========================================="
    echo "❌ 推送失败"
    echo "=========================================="
    echo ""
    echo "可能的原因："
    echo "1. 需要 GitHub 认证"
    echo "2. 没有 Personal Access Token"
    echo ""
    echo "解决方案："
    echo "1. 访问 https://github.com/settings/tokens"
    echo "2. 创建新的 Personal Access Token"
    echo "3. 勾选 'repo' 权限"
    echo "4. 再次运行此脚本"
    echo ""
fi


